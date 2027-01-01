# Docker Sandboxes Setup for AI Coding Agents

## Architecture

![Docker Sandboxes architecture](../images/docker-sandboxes-architecture.svg)

---

One reference configuration for running AI coding agents against OpenEMR in an
isolated environment. Each agent runs in a microVM with its own kernel, its own
Docker daemon, and its own network stack, so it can bring up a full OpenEMR demo
stack without touching your host Docker or your host filesystem outside the
directory you share with it.

This is an alternative to the
[LXC appliance configuration](claude-appliance-setup.md), not a replacement for
it. Both satisfy the universal rules in the repository's `CLAUDE.md`. Pick
whichever fits your machine and your comfort with the tradeoffs below.

## Quick start

The whole path in one place, using a sandbox named `openemr`. Each line names
the step that explains it; read that step before you run the line for the first
time.

```bash
# On the host
curl -fsSL https://get.docker.com | sudo REPO_ONLY=1 sh   # Step 1
sudo apt install docker-sbx                               # Step 1
sbx login                                                 # Step 2
sbx secret set github                                     # Push access
mkdir -p ~/openemr-agent && cd ~/openemr-agent            # Step 3
git clone https://github.com/<your-username>/openemr.git  # Step 3
nano sbx-bootstrap.sh && chmod +x sbx-bootstrap.sh        # Step 5 (paste it)
sbx create --name openemr claude ~/openemr-agent          # Step 4
sbx ls                                                    # Step 4 (check it)
sbx exec -it openemr ./sbx-bootstrap.sh                   # Step 5
sbx run --name openemr                                    # Step 4 (the agent)

# Ask the agent (Step 6):
#   "Create a worktree for <branch-name> with easy-light and start it"

# On the host, in another terminal
sbx port publish openemr 9301:9301 8311:8311              # Step 7
```

## Why this approach

- **Hypervisor boundary.** Each sandbox is a microVM with its own kernel, not a
  container sharing yours. Nested Docker needs no privileged container and no
  relaxed AppArmor or SELinux policy.
- **Short setup.** Install one package, sign in, run two commands.
- **Outbound network policy** is built in (`Open`, `Balanced`, `Locked Down`,
  plus per-host allow and deny rules).
- **Credentials stay on the host.** GitHub tokens are attached to outbound
  requests by a host-side proxy and never enter the sandbox filesystem.

## Tradeoffs to know before you start

- **This guide covers Ubuntu 24.04 or later** with KVM available. `sbx` did not
  install on Ubuntu 22.04 in testing. Docker documents other platforms, which
  this guide does not.
- **Requires a Docker account.** Sign-in is mandatory. See the note on separate
  accounts below if you are a member of the OpenEMR Docker organization.
- **The `sbx` CLI collects usage telemetry.** Turn it off with
  `sbx settings set telemetry.disabled true` followed by `sbx daemon restart`.
  The `SBX_NO_TELEMETRY` environment variable stopped working in sbx 0.57.
- **The agent can push to your fork but cannot open the pull request** — a
  fine-grained token covers one resource owner. See
  [Opening pull requests](#opening-pull-requests).
- **SSH deploy keys do not work** from inside a sandbox — see
  [Push access](#push-access).
- **Ports are not published to the host automatically** — see
  [Step 7](#step-7--publish-ports-to-your-host).
- **A sandbox has a fixed amount of memory.** It is a VM, and by default it gets
  half of the host's memory (at most 32 GiB) and all of its CPUs. The summary
  `sbx create` prints shows both. A host with 7.7 GB of RAM gave its sandbox
  3.8 GiB and 4 CPUs, and an earlier sandbox on that host was killed for running
  out of memory. On a small host, use the `easy-light` environment as this guide
  does, keep one worktree stack up at a time, and stop other sandboxes first
  (`sbx stop <sandbox-name>`). To choose the size yourself, pass `--memory` when
  you create the sandbox, for example `sbx create --memory 8g ...`.

## Requirements

- Ubuntu 24.04 or later, x86-64 or arm64
- KVM available and your user in the `kvm` group
- A Docker account (free)
- A fork of `openemr/openemr` on GitHub
- The GitHub CLI (`gh`) on the host, signed in as yourself, for opening pull
  requests (see [Opening pull requests](#opening-pull-requests))
- Either an Anthropic API key or a Claude subscription, to use Claude Code

Check KVM:

```bash
ls -l /dev/kvm
groups | grep -q kvm && echo "in kvm group" || sudo usermod -aG kvm "$USER"
```

Log out and back in, or run `newgrp kvm`, if you had to add yourself.

## Step 1 — Install sbx

These are the commands used when this guide was written. If they no longer work,
use the install steps in [Docker's Sandboxes documentation](https://docs.docker.com/ai/sandboxes/get-started/).

If you already run Docker Engine on this host, add Docker's apt repository
without reinstalling the engine:

```bash
curl -fsSL https://get.docker.com | sudo REPO_ONLY=1 sh
sudo apt install docker-sbx
```

To install Docker Engine and `sbx` together:

```bash
curl -fsSL https://get.docker.com | sudo SBX=1 sh
```

> If a previous release upgrade left Docker's apt repository pinned to an older
> Ubuntu codename, `apt` will not find `docker-sbx`. Re-run the `REPO_ONLY=1`
> line above to refresh it, and confirm `/etc/apt/sources.list.d/docker.list`
> names your current codename.

## Step 2 — Sign in

```bash
sbx login
```

This prints a device code and a URL. Open the URL in a browser and enter the
code — no browser is needed on the machine running `sbx`, which matters on a
remote or headless machine.

> **If you are a member of the OpenEMR organization on Docker Hub, use a
> separate Docker account for sandboxes.** On hosts without a desktop keyring
> the credential is stored in a file. An account that can push images to the
> OpenEMR organization should not have its token sitting in a file used by an
> autonomous agent. A free second account with no organization membership is
> enough.

On first `sbx run` you are asked to pick a global network policy. `Balanced`
(default deny with common developer sites allowed) is sufficient for OpenEMR
work — it did not block image pulls, Composer, or npm during testing. Change it
later with `sbx policy`.

Check what the policy actually blocks before relying on it — in particular
whether a sandbox can reach other machines on your network. "Common developer
sites allowed" does not say whether private address ranges are denied, and many
OpenEMR contributors have clinic or server systems on the same LAN. From inside
a sandbox:

```bash
curl -sS --max-time 5 http://<a-host-on-your-lan>/ >/dev/null; echo "lan: $?"
curl -sS --max-time 5 https://github.com/ >/dev/null;        echo "github: $?"
```

The second should succeed and the first should not. If the LAN request goes
through, tighten it — `Locked Down` plus explicit allow rules is the stricter
starting point, at the cost of adding hosts as you hit them.

A failed request only shows that port 80 on that host is closed to the sandbox,
or that nothing answers there. It says nothing about other ports or hosts. Run
the same check for each LAN service that must stay out of reach (for example
`nc -zv -w 5 <host> 22` for SSH, or the port of a clinic server), and read the
rules that are actually in force with `sbx policy ls`. Check again after any
change to the network policy.

## Step 3 — Lay out the git parent directory

`openemr-cmd` creates worktrees as *siblings* of the primary repository, so the
clone needs a parent directory of its own. This guide calls it the git parent
directory and uses `~/openemr-agent` for it. It is an ordinary directory, not a
repository: the clone and the worktrees live under it. Use a directory that
holds nothing else, because the sandbox can read and write everything in it (see
[The shared git parent directory is not protected](#the-shared-git-parent-directory-is-not-protected)).
Do not use a directory such as `~/git` that already holds your other clones.

```
~/openemr-agent/
├── openemr/                  # primary repo
├── openemr-wt-<slug>/        # worktrees created by openemr-cmd
└── sbx-bootstrap.sh          # see Step 5
```

```bash
mkdir -p ~/openemr-agent && cd ~/openemr-agent
git clone https://github.com/<your-username>/openemr.git
```

## Step 4 — Start a sandbox from the git parent directory

**Run `sbx` from `~/openemr-agent`, not from `~/openemr-agent/openemr`.**

`sbx` mounts the directory you invoke it in. If you start it inside the
repository, the sandbox cannot write to the parent, and
`openemr-cmd worktree add` fails with:

```
fatal: could not create leading directories of
'.../openemr-wt-<slug>/.git': Permission denied
```

Starting from the parent mounts the whole git parent directory, so sibling worktrees
can be created normally.

```bash
cd ~/openemr-agent
sbx run claude
```

Substitute another agent name if you use a different tool — `sbx run shell`
gives a plain shell, which is useful for verifying the stack without an agent.
Run `sbx run --help` for the current list.

Claude Code needs either an Anthropic API key or a Claude subscription. To use
a key, store it on the host with `sbx secret set anthropic` and paste it at the
prompt. Otherwise, run `/login` inside Claude Code the first time. Set up the
GitHub secret in [Push access](#push-access) before the agent needs to push, or
before you start if you prefer.

Recent `sbx` releases deliver the agents as kits, so `sbx create` and
`sbx run` may print a note such as "claude now ships as a kit". The command
stays the same and nothing needs to change. The first run downloads the kit
image, even if older sandboxes already exist on the host. The built-in agent kits
are based on Debian, where the earlier templates were based on Ubuntu, so
packages you install by hand may have different names or versions.

### Name the sandbox

A name lets you come back to the same sandbox from any directory. Give the git
parent directory explicitly when you create it:

```bash
sbx create --name openemr claude ~/openemr-agent
sbx run --name openemr                              # attach, now or later
```

**Do not leave the path off `sbx create`.** Without a path it creates a sandbox
with no workspace mounted. `sbx run <agent>` is different: without a path it
mounts the current directory.

### Check that your files are mounted

```bash
sbx ls
```

The `WORKSPACE` column must show your git parent directory. A `-` there means
nothing is mounted: the agent starts in an empty `/home/agent/workspace` and sees
none of your files. To fix it, remove the sandbox and create it again with the
path.

### Remove and recreate a sandbox

```bash
sbx rm openemr
```

Removal deletes everything inside the sandbox, including the databases of your
worktree stacks, but not the git parent directory. See [Disk space](#disk-space)
for the details.

**Run `sbx rm` on its own.** It asks for a `y/N` confirmation. If you paste
several commands at once, the next pasted line is taken as the answer and the
removal is declined without an error, so a later `sbx run --name openemr`
attaches to the old sandbox. Check with `sbx ls` that it is gone before you
create it again.

## Step 5 — Bootstrap the sandbox

Only the git parent directory is shared with the sandbox. Everything else in a
sandbox's filesystem is discarded when it is removed, so `openemr-cmd` — which
lives in `openemr-devops`, not in this repository — must be installed in each
new sandbox.

Save the following as `~/openemr-agent/sbx-bootstrap.sh` and `chmod +x` it. Sandboxes
started from the git parent directory (Step 4) can see it. Run it once inside each
new sandbox, before you give the agent any work. The first run writes the rules
file (`CLAUDE.md`) that the agent reads when it starts, so an agent session that
was already running when you ran the script does not have the rules yet. Either
run the script from a plain shell sandbox (`sbx run shell` from the same
directory) before you start the agent, or, if you ran it from inside Claude Code
with `! ./sbx-bootstrap.sh`, exit Claude Code and start it again. With a named
sandbox, you can run it from the host before you start the agent:
`sbx exec -it openemr ./sbx-bootstrap.sh`.

````bash
#!/bin/bash
# sbx-bootstrap.sh — run INSIDE a Docker Sandbox, once per sandbox.
#
#   cd ~/openemr-agent && sbx run claude       # or: sbx run shell
#   ./sbx-bootstrap.sh               # inside the sandbox
#
# Installs openemr-cmd and creates an agent rules file in the git parent
# directory if one is not already there. Safe to re-run.

set -euo pipefail

PARENT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
DEVOPS_DIR="${HOME}/openemr-devops"
RULES_FILE="${PARENT_DIR}/CLAUDE.md"

echo "==> git parent directory: ${PARENT_DIR}"

if [[ ! -d "${PARENT_DIR}/openemr" ]]; then
  echo "No openemr checkout found at ${PARENT_DIR}/openemr." >&2
  echo "Run this from the git parent directory, not from inside the repo." >&2
  exit 1
fi

if command -v openemr-cmd >/dev/null 2>&1; then
  echo "==> openemr-cmd already installed: $(openemr-cmd --version)"
else
  echo "==> installing openemr-cmd"
  if [[ -d "${DEVOPS_DIR}/.git" ]]; then
    git -C "${DEVOPS_DIR}" pull --ff-only
  else
    git clone --depth 1 https://github.com/openemr/openemr-devops.git "${DEVOPS_DIR}"
  fi
  sudo install -m 0755 \
    "${DEVOPS_DIR}/utilities/openemr-cmd/openemr-cmd" \
    /usr/local/bin/openemr-cmd
  echo "==> installed: $(openemr-cmd --version)"
fi

if [[ -f "${RULES_FILE}" ]]; then
  echo "==> rules file already present: ${RULES_FILE}"
else
  echo "==> writing ${RULES_FILE}"
  cat > "${RULES_FILE}" <<'RULES'
# Agent rules — OpenEMR in a Docker Sandbox

## Read first

The authoritative rules for this codebase are in `openemr/CLAUDE.md`. Read that
file before making any change. It covers the worktree lifecycle, the
`openemr-cmd` devtools, port offsets, and the golden rules. Everything below is
specific to running inside a Docker Sandbox and does not replace it.

## Orientation

```bash
git rev-parse --show-toplevel   # confirm which repo you are in
openemr-cmd worktree list       # worktrees, status, assigned ports
```

## Sandbox specifics

- The git parent directory is mounted from the host. Worktrees created by
  `openemr-cmd` are siblings of `openemr/` and live on the host filesystem.
- `openemr-cmd` is installed per sandbox by `sbx-bootstrap.sh`. If it is
  missing, run that script rather than installing it by hand.
- Ports are not published to the host automatically. After starting a stack,
  tell the human the assigned ports and that they need to run
  `sbx port publish <sandbox-name> <port>:<port>` on the host. You cannot do
  this from inside the sandbox.
- Git pushes go over HTTPS; the token is attached by a host-side proxy. Do not
  try to configure SSH keys. Push from the sandbox yourself rather than asking
  the human to push from the shared directory.
- You cannot open a pull request against `openemr/openemr`. Push the branch to
  the fork, then write the PR body to `<git-parent-dir>/pr-<branch-slug>.md` as plain
  markdown — no title line, no code fences, no script — and tell the human the
  file name and a suggested title. Use one file per branch.

## Rules

- Use `openemr-cmd` for all worktree and stack operations. Do not call
  `git worktree add/remove` or `docker compose` directly — it will corrupt the
  state `openemr-cmd` manages.
- Never push to `master` or `main`, or to any branch you did not create.
- Open pull requests as ready for review. Use a draft only when the human asks
  for one, or when the work is knowingly incomplete and the body says so.
- Never run `openemr-cmd worktree remove` on your own initiative. It deletes the
  worktree directory and its Docker volumes, including the database. Only run it
  when the human names a specific worktree, and only after confirming
  `git status --porcelain` and `git log @{upstream}..` are both empty there.
- Do not edit `.worktrees.json` by hand.
RULES
fi

echo
echo "==> ready"
echo "    openemr-cmd : $(command -v openemr-cmd)"
echo "    rules file  : ${RULES_FILE}"
````

Run it inside the sandbox:

```bash
./sbx-bootstrap.sh
```

The rules file it writes lives in the git parent directory, so it persists across
sandboxes and is written only once. The `openemr-cmd` install is per sandbox.

### Why the rules file sits in the git parent directory

Agents are launched from the git parent so that sibling worktrees can be created
(Step 4), which is one level above the repository's own `CLAUDE.md`. A rules
file at the launch directory is picked up at startup and points the agent at
`openemr/CLAUDE.md`, which remains the authoritative source. Edit the file
freely — the script will not overwrite an existing one.

## Step 6 — Create a worktree and start a stack

Normally you ask the agent for this, for example "create a worktree for
`<branch-name>` with easy-light and start it". The rules file from Step 5 tells it
to use `openemr-cmd`. To do it yourself, open a shell in the sandbox
(`sbx exec -it <sandbox-name> bash`) and run, from the repository directory:

```bash
cd <git-parent-dir>/openemr
openemr-cmd worktree add <branch-name> -b --env easy-light --start
openemr-cmd worktree list
```

`-b` creates the new branch from `openemr/openemr` master. Leave it off to check
out a branch that already exists. `worktree list` reports each worktree's port
offset and ports; the examples below use offset 1, so substitute the ports you
see. The first boot of the OpenEMR flex image runs Composer and npm and takes
several minutes; watch the container log with `openemr-cmd dl`.

The example uses `--env easy-light`, which leaves out Selenium, CouchDB, and
Mailpit, because the sandbox's memory is fixed (see
[Tradeoffs](#tradeoffs-to-know-before-you-start)).

Confirm it is serving from inside the sandbox before testing from your browser:

```bash
curl -k -I https://localhost:9301
```

A `302` to `interface/login/login.php` means the stack is up. A broken pipe or
connection reset means it is still building.

## Step 7 — Publish ports to your host

Sandbox ports are **not** published to the host automatically, and this cannot
be done from inside the sandbox. From the host:

```bash
sbx ls                                              # find the sandbox name
sbx port publish <sandbox-name> 9301:9301 8311:8311
sbx port ls <sandbox-name>                          # confirm
```

Ports can be published on a running sandbox — no restart needed. Publishing
without a protocol binds `127.0.0.1` only; if your browser resolves `localhost`
to `::1` and refuses to connect, use `https://127.0.0.1:9301`, or publish with
an explicit `/tcp` to bind both address families.

Open `https://localhost:9301` and click through the self-signed certificate
warning. You should see the OpenEMR login screen.

Publish the ports for each worktree offset you use. At offset 1 that is 9301
(HTTPS), 8301 (HTTP), 8311 (phpMyAdmin), and 8321 (MySQL); see the port table in
`openemr/AGENTS.md` (which `openemr/CLAUDE.md` imports) for the offset formulas
and the remaining services.

If `sbx` runs on a remote or headless machine, forward the port to your own
machine over SSH, for example `ssh -L 9301:localhost:9301 <host>`, and browse to
`https://localhost:9301` there.

## Push access

SSH deploy keys do **not** work from inside a sandbox. The sandbox mounts only
your git parent directory, so it cannot read `~/.ssh/config` and cannot resolve a host
alias defined there.

Use an HTTPS remote and let `sbx` broker the token instead. The token is
attached by a host-side proxy and never enters the sandbox filesystem.

1. Create a fine-grained personal access token on GitHub with the resource owner
   set to **your own account**, limited to **only the repositories you want the
   agent to work in** (your fork, plus any of your own repositories where it
   should open and merge pull requests), with:

   | Permission | Level |
   |------------|-------|
   | Metadata | Read |
   | Contents | Read and write |
   | Pull requests | Read and write |
   | Issues | Read and write |

   Pull requests and Issues let the agent open and manage pull requests and
   issues inside the repositories the token covers. That includes merging, so
   list only repositories where you are comfortable with the agent merging, and
   protect `master` or `main` there with branch protection if you are not. The
   token does not reach `openemr/openemr`.

   Pushes that change files under `.github/workflows/` are refused for this
   token, by design: leave the Workflows permission (the `workflow` scope on a
   classic token) off. A token that can write workflows lets the agent create
   GitHub Actions that run on GitHub's runners under your account, with your
   fork's secrets, outside the sandbox. Push those commits yourself from a clone
   outside the shared directory.

2. Store it as a sandbox secret. Run this on the host and paste the token at the
   prompt:

   ```bash
   sbx secret set github
   sbx secret ls
   ```

   Do not use `--command 'gh auth token'` here. That hands the sandbox your
   personal `gh` login instead of the fork-limited token. Do not pass the token
   with `-t` either, because it ends up in your shell history. To rotate the
   token, run the same command again.

   If `sbx secret ls` lists the secret but a push from the sandbox still fails
   with `could not read Username for 'https://github.com'`, save the secret
   again. A re-save fixed it in testing even though the first save had shown as
   uploaded.

   This stores the token globally for your user, so every sandbox you create uses
   it. Use `--sandbox <name>` if you want a particular sandbox to carry a
   different credential.

3. Use an HTTPS origin in your clone (skip this if you cloned over HTTPS in
   Step 3):

   ```bash
   cd ~/openemr-agent/openemr
   git remote set-url origin https://github.com/<your-username>/openemr.git
   ```

Verify from inside a sandbox before relying on it:

```bash
git push origin HEAD:refs/heads/sbx-auth-test --dry-run
```

## The shared git parent directory is not protected

The microVM isolates the agent's processes, filesystem, and network. The
directory you mount is shared by design, and the agent can write anywhere in it
— the whole git parent directory, not just the repository: every worktree, the
bootstrap script, and anything else you keep there.

That includes git's own configuration. `.git/config` values such as
`core.sshCommand`, `core.hooksPath`, and `credential.helper`, scripts under
`.git/hooks/`, and filter drivers declared in `.gitattributes` all cause git to
execute commands, and they are ordinary files in the shared directory. If you
run a git command against that clone from your own account — push, fetch,
checkout, or commit — git acts on whatever those files say, with your
credentials.

No sandbox boundary prevents this, because nothing escapes: the agent writes a
file in a directory you chose to share, and your own git command reads it.

**Keep a separate clone outside the shared directory** for git work you do under
your own identity — signing, pushing to remotes you care about, or anything
using your personal SSH key. Fetch the agent's branch there and work from there.
Treat the shared directory as the agent's.

## Opening pull requests

An agent inside a sandbox can push to your fork but cannot open a pull request
against `openemr/openemr`, because of how the credential is scoped rather than
any sandbox limitation.

Creating a cross-repo pull request needs access to both repositories: the head
repository to read the branch, and the base repository to open the request. A
fine-grained token belongs to a single resource owner, so one token cannot cover
both your fork and the organization's repository. `sbx` stores one `github`
secret per sandbox, so the agent has one identity to work with.

Keeping the sandbox token off `openemr/openemr` is the right trade. The
practical workflow:

1. The agent pushes the branch to your fork.
2. The agent writes the PR body to `<git-parent-dir>/pr-<branch-slug>.md` as plain
   markdown, and suggests a title.
3. You read that file and pass it to `gh pr create --body-file` on the host,
   from a clone outside the shared directory, authenticated as yourself.

For example:

```bash
body_file=$(mktemp)
if python3 -I - ~/openemr-agent/pr-<branch-slug>.md > "$body_file" <<'PY'
import os, shutil, stat, sys
fd = os.open(sys.argv[1], os.O_RDONLY | os.O_NOFOLLOW)
if not stat.S_ISREG(os.fstat(fd).st_mode):
    raise SystemExit("PR body is not a regular file")
with os.fdopen(fd, "rb") as source:
    shutil.copyfileobj(source, sys.stdout.buffer)
PY
then
    less "$body_file"                  # read it before you submit it
    read -r -p "Open the PR? [y/N] " answer
    if [ "$answer" = y ]; then
        cd ~/src/openemr               # your own clone (not the shared one); see below
        gh pr create --repo openemr/openemr \
          --head <your-username>:<branch-name> \
          --title "<title>" \
          --body-file "$body_file"
    fi
else
    echo "Could not read the PR body; no pull request opened."
fi
rm -f "$body_file"
```

If the body file cannot be read safely, nothing is opened, and nothing is opened
unless you answer `y` after reading it.

Add `--draft` only if the work is knowingly incomplete.

Your own clone is any ordinary clone of your fork outside `~/openemr-agent`, for
example `git clone https://github.com/<your-username>/openemr.git ~/src/openemr`.
`gh pr create` uses it only to find the repository, and `--head` names the branch
on your fork.

Have the agent write a body file. The body is read as data. Supplying the title
yourself is also worth it — it is the first thing a reviewer sees.

The Python snippet stands in for a plain `cat` because the agent can write
anywhere in the shared directory, including replacing the body file with a
symlink. `cat` would follow it with your permissions and put whatever you can
read, such as your SSH keys or the `gh` token in `~/.config/gh/hosts.yml`, into
the pull request body. `O_NOFOLLOW` refuses a symlink at the file itself and the
`fstat` check refuses anything that is not a regular file. It does not cover a
symlinked parent directory, so read the body before you submit it.

A per-branch filename matters if you run several agents at once. The rules file
written by `sbx-bootstrap.sh` already instructs agents to follow this pattern.

Reading works normally, so the review cycle is not affected: an agent can run
`gh pr view <n> --repo openemr/openemr --comments` and `gh pr checks`, act on
the feedback, and push fixes to the fork — which updates the pull request.

## Disk space

Each sandbox has its own Docker daemon, and `/var/lib/docker` inside it is a
fixed-size disk. Worktree stacks add up quickly: one OpenEMR stack takes about
3.8 GB (about 2.2 GB of volumes, which include its own copy of `vendor/` at
roughly 820 MB, plus about 1.6 GB of container layers). The default disk is
10 GB, which holds about two stacks, and a full disk makes the next
`openemr-cmd worktree up` fail partway through the install.

- **Set the size before you create a sandbox.** `sbx settings get
  sandbox.disk.dockerVolume` prints the size new sandboxes get (`10g` by
  default). The setting applies only to sandboxes created after it changes, and
  an existing sandbox's disk is never resized, so raise it before `sbx create`
  or the first `sbx run`, for example `sbx settings set sandbox.disk.dockerVolume 100g`
  for room for several worktrees. To size a single sandbox instead, set
  `DOCKER_SANDBOXES_DOCKER_SIZE` when you create it.
- **The disk is a sparse file on the host.** It lives under
  `~/.local/state/sandboxes/.../com.docker.volume.driver.v1.block/images/<name>-docker.img`,
  on the host's root filesystem rather than the disk holding your git parent
  directory. It grows as the sandbox uses space but does not shrink when you
  free space inside the sandbox, so size it for what you expect to need.
- **Look inside first.** Run `docker system df` in the sandbox, and stop or
  remove worktree stacks you are done with using `openemr-cmd worktree stop`
  or `openemr-cmd worktree remove`.
- **From the host,** `sbx df` shows disk used by images, containers, and
  managed volumes (`sbx df --verbose` lists each one). `sbx prune` removes all
  stopped sandboxes (preview with `sbx prune --dry-run`) and `sbx rm
  <sandbox-name>` removes a specific one. Removal cannot be undone. It deletes
  everything in the sandbox, including secrets scoped to that sandbox, except
  your mounted directories and any volumes `sbx volume ls --sandbox
  <sandbox-name>` shows as retained.

## Moving to a second machine

Copying the git parent directory to another computer brings the clone, the
worktrees, `sbx-bootstrap.sh`, the rules file, and `openemr/.worktrees.json`. It
does not bring:

- the sandbox itself, or anything installed in it, such as `openemr-cmd`
- the sandbox's Docker images and volumes, including each worktree's database
- the agent's session history
- your `sbx` sign-in, secrets, network policy, and settings

Keep the directory at the same absolute path, because each worktree's `.git` file
points to the primary repository by absolute path. Then, on the new machine:

1. Install `sbx`, sign in, and store the GitHub secret (Steps 1 and 2 and
   [Push access](#push-access)). These belong to your user on that host.
2. Create the sandbox with the path and run the bootstrap (Steps 4 and 5).
3. Start the agent as usual (`cd ~/openemr-agent && sbx run --name
   <sandbox-name>`) and ask it to bring up the worktree you need. Its database
   starts out new, because the old one stays in the first machine's sandbox.
4. Publish the worktree's ports on the new machine (Step 7).

Work on a branch from one machine at a time, and move work between them by
pushing and pulling, not by copying the directory again. Files outside the
repository, such as notes or the rules file, aren't in git, so copy those
yourself.

## Notes and limitations

- Sandboxes do not inherit your user-level agent configuration (for example
  files under `~/.claude`). Configuration in the workspace is available inside
  the sandbox, which is what the rules file in Step 5 relies on.
- Agents run without approval prompts by default, because the sandbox is the
  boundary. To re-enable prompts, change the permission mode inside the session,
  or define a sandbox kit that drops the permission-skipping flag from the
  agent's entrypoint.
- Docker's sandbox kit and skill features are Early Access and Experimental
  respectively. A kit could package `openemr-cmd` and replace the bootstrap
  script, but that is not documented here because those interfaces may change.
- Running several agents in parallel is possible but has not been verified in
  this configuration. Note that Claude Code and the Claude apps draw from one
  subscription allowance, so parallel agents consume it proportionally faster.

## Verified configuration

Tested on Ubuntu 24.04.5 with the `easy-light` environment: sandbox creation,
bootstrap, worktree creation, stack start, browser access from the host over a
published port, a branch push to a fork, and the pull request workflow above.
The `easy` and `easy-redis` environments and multi-worktree parallel operation
have not been tested under `sbx`.

The `WORKSPACE` check, the pasted `sbx rm` answer, and the memory figures were
observed on sbx v0.57.0.
