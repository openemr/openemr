# OpenEMR Release Mechanism: Gaps & Open Questions

Working notes — gaps surfaced during release-automation exploration that
aren't blockers but warrant follow-up. Captures things surfaced during
the release-mechanism migration (now complete) and the shipped release
cycles that exercised the migrated automation (8.2.0 from rel-820,
2026-07-08). Earlier entries were framed against an upcoming manual
8.1.1 cycle from rel-810; that release was abandoned before ship (see
the Quick context below), and the affected entries carry the
then-current framing preserved as historical context.

**Last updated:** 2026-09-20

Migration-related gaps also appear in the planning doc's `## Deferred /
known debt` section:
[`release-mechanism-migration-from-devops.md`](release-mechanism-migration-from-devops.md).

**Artifact-testing gap tracked separately.** "How do we verify the shipped
Docker image + release tarball actually install and upgrade cleanly for
end users?" is not a gap in release-mechanism scope — it's being
addressed by the sibling
[`artifact-acceptance-testing-plan.md`](artifact-acceptance-testing-plan.md)
(openemr/openemr#12811, draft). Anyone reading this file looking for
that gap: it's not here on purpose. It sits at a distinct layer —
release-mechanism owns the *pipeline that produces* artifacts;
acceptance-testing owns the *verification that they work*.

## Quick context

- **Release-mechanism migration complete.** All release-mechanism code
  lives in `openemr/openemr` (conductor + build + ship-release +
  finalize) and `openemr/website-openemr` (docs + announcements). The
  devops-side release surface was wholesale-deleted 2026-07-23 by
  `openemr-devops#863` (workstream 7 Phase 6, closing umbrella
  `openemr-devops#664`). No release automation remains in
  `openemr/openemr-devops`.
- **8.1.1 was abandoned.** It appears throughout this doc's earlier
  entries as "the next planned release" because that framing was
  correct when those entries were written. It never shipped; the
  first release after the migration completed was 8.2.0 (shipped
  2026-07-08 to 2026-07-09 from `rel-820`).
- **Latest rel-branch cut:** `rel-840` cut from master on 2026-09-10
  — third exercise of `branch-cut-automation.yml` (rel-820 was the
  first on 2026-07-02, rel-830 the second on 2026-08-12). Surfaced 1
  latent bug in the `docker/container_benchmarking/` upgrade test
  (recreate wipes the writable-layer writeback that syncs code
  version to `/root/`, so the recreate-boot `check_upgrade` guard
  now fails — root cause landed in openemr/openemr#13614 on
  2026-08-25 as the restart→recreate change and hadn't been
  exercised by a branch-cut PR before rel-840); took a false-start
  fix + revert + correct-fix cascade same day. See
  [G34](#g34--rel-840-cut-surfaced-docker-upgrade-process-test-recreate-bug--discovered-2026-09-10-all-shipped-2026-09-10)
  for the full forensic + systemic lesson. G31 remains the anchor
  for rel-830-cut regressions.
- **Recent releases:**
  - `8.4.0` shipped 2026-09-13 from `rel-840` — second automated
    ship via `ship-release.yml`. Surfaced 3 latent bugs in the
    acceptance-recovery path (root cause + 2 downstream when the
    recovery path itself was first exercised) plus a workflow-shape
    invariant lint; see [G35](#g35--first-ship-of-840-surfaced-3-latent-acceptance-recovery-bugs-in-cascade--discovered-2026-09-13-all-shipped-2026-09-13)
    for the full forensic + systemic lesson.
  - `8.3.0` shipped 2026-08-18 from `rel-830` — first-ever
    end-to-end automated ship via `ship-release.yml`. Surfaced 7
    latent preflight-deadlock gates + a merge-API permission bug;
    see [G33](#g33--first-automated-ship-830-surfaced-7-latent-preflight-deadlock-gates-in-cascade--discovered-2026-08-17-through-08-18-all-shipped-2026-08-18).
- **Most recent release:** `8.4.1` shipped 2026-09-20 from `rel-840`
  — first patch-cadence exercise of the automated ship pipeline.
  Patch-prep PRs merged 2026-09-17 (openemr/openemr#14071 rel-side
  + openemr/openemr#14072 master-side); release-prep + release-finalize
  draft pair regenerated 2026-09-19 with the G41 fix applied. Cut
  phase surfaced 5 gaps (G38 / G39 / G40 / G41 / G42); ship day
  itself surfaced 4 more (G43 dry-run acceptance skip caught the day
  before, G44 patch-prep row-template `gate_with_acceptance` omission
  caught during finalize-diff review, G45 preflight script missing
  from byte-identical manifest — publish job exit 127 mid-ship, G46
  acceptance-docker concurrency-race cancelled docker publish —
  recovered via docker-acceptance-only.yml). All 4 ship-day gaps
  had fixes landed same day; 8.4.1 tarball + zip + docker images
  + release-amendment + docs + announcement all live.
- **Canonical runbook:** `docs/RELEASE_PROCESS.md` in
  `openemr/openemr` is the release manager's day-to-day reference.
  This doc is the follow-up gap log — things surfaced during automation
  work that warrant a fix but aren't blockers.

## Gaps identified

### G1 — Bogus `--skip-globals` flag in `release-prep.yml` invocation

- **What:** `release-prep.yml`'s "Run release-prep mutators" step invokes
  `php bin/console openemr:release-prep --skip-globals --target-version=$V --scope=rel`.
  But `ReleasePrepCommand::configure()` (`src/Common/Command/ReleasePrepCommand.php`)
  defines only four options: `target-version`, `scope`, `image-digest`,
  `project-dir`. There is no `--skip-globals` option. `GlobalsIncMutator`
  is unconditionally wired into `buildDefaultRelMutators()` and runs on
  every rel-scope invocation. The flag appears to have been copy-pasted
  from `SwaggerRegenMutator`'s internal shell-out to
  `openemr:create-api-documentation --skip-globals` (which does have that
  option) and never questioned.
- **Effective status:** the flag is likely being silently ignored by
  Symfony console (verify) or should error out (`OptionDefinition::None`
  → `The "--skip-globals" option does not exist.`). Either way the
  intended-vs-actual mismatch documented in earlier iterations of this
  entry ("mutator intentionally disabled in production") was wrong:
  `GlobalsIncMutator` has always run. Prior manual releases still edited
  `library/globals.inc.php` by hand because at the time the mutator
  either didn't exist yet or wasn't wired.
- **Follow-up:** either delete the `--skip-globals` line from
  `release-prep.yml` (cosmetic; matches actual runtime behavior) or
  wire the option through `ReleasePrepCommand::configure()` +
  mutator-selection so it becomes an actual production guard. Cosmetic
  delete is the simpler read; verify no unspoken production expectation
  depends on the flag before removing.
- **Status:** documented, not yet fixed. Rabbit round 1 on
  openemr/openemr#12599 caught the discrepancy; this entry replaces the
  earlier "not investigated" framing.

### G2 — Post-release version bump (rel-810 → next "-dev")  *(effectively covered 2026-07-20 — workstreams 2 + 6)*

- **What:** After v8_1_1 is tagged, rel-810's `version.php` needs to
  advance to something like "8.1.2-dev" so subsequent pushes correctly
  enter the 8.1.2 cycle (per the conductor's expected starting state).
  Not visible in the obvious mutator set at the time this gap was
  filed.
- **Why I care:** If this isn't automated, it's a manual post-release
  step that has to happen between cycles. Otherwise rel-810 keeps trying
  to re-release 8.1.1.
- **Effective status (verified 2026-07-20):** covered in code, though
  never closed here.
  - Master-side bump handled by `VersionPhpMasterMutator` (workstream
    2, invoked via branch-cut).
  - Rel-side patch-cycle bump remains a manual `$v_patch` edit by the
    maintainer. That edit is what fires `patch-prep-automation.yml`
    (workstream 6 / openemr/openemr#12697); the workflow then runs
    `PatchPrepReleaseTargetsMutator`, which inserts the new
    release-targets row + removes the unreleased placeholder. The
    mutator reacts to the version bump; it does not perform it.
  - Not fully traced across a complete post-tag → next-push cycle (the
    original TODO). Coverage is much better than the original "not
    investigated" framing, but a formal cycle trace hasn't been done.
- **TODO (optional, low-priority):** trace `version.php` state across a
  complete cycle to confirm the mutator pair leaves no manual seam
  between the tag write and the next dev push on the same rel branch.

### G3 — `SqlUpgradeSkeletonMutator` behavior  *(investigated 2026-06-22 — master-only + unwired)*

- **What it does:** Master-only mutator. Scaffolds
  `sql/<from>-to-<to>_upgrade.sql` where `<from>` is read from the
  current master `version.php` (`$v_major.$v_minor.$v_patch`) and
  `<to>` is the conductor's target version. Body is the comment-meta-
  language header from the most recent existing `sql/*-to-*_upgrade.sql`,
  no SQL statements. Idempotent (no-op if the file already exists or
  if from == to). Reference:
  `src/Common/Command/ReleasePrep/Mutator/SqlUpgradeSkeletonMutator.php`,
  class docstring line 3: *"Master-only: scaffold the next
  sql/X_Y_Z-to-A_B_C_upgrade.sql file by copying the comment-meta-
  language header from the most recent upgrade file."*
- **Master-only means scope=master only.** The mutator is in the
  conductor's `--scope=master` mutator set, not `--scope=rel`. So:
  - **Releases from rel-* branches do NOT auto-drop a new SQL
    skeleton.** Conductor runs with `--scope=rel` (per `release-prep.yml`)
    and SqlUpgradeSkeletonMutator simply isn't in that set.
  - **Master-side conductor runs would drop it**, but those runs have
    no workflow path today (see G4). The mutator is currently
    pure-code-with-no-trigger.
- **Practical consequence:** the SQL skeleton work is entirely manual
  today. For rel-branch releases, maintainer creates the next-cycle
  blank file by hand (see "Per-release-on-rel-branch" section below for
  the manual procedure, including the cross-branch master sync + the
  file-rename dance on master).
- **When G4 lands**, master-side conductor runs (workflow_dispatch
  with `scope=master`) would auto-drop the master-side blank, leaving
  only the rel-branch-side blank + master-side rename dance as manual
  steps.
- **Consumed 2026-07-01 by workstreams 2 + 6.** Workstream 2's
  branch-cut automation (openemr/openemr#12696) now runs
  `SqlUpgradeSkeletonMutator` as part of `openemr:branch-cut --side=master`
  when a `rel-NNN0` is cut — auto-dropping the master-side blank at
  cut time as anticipated. Workstream 6's patch-prep automation
  (openemr/openemr#12697) then handles the master-side rename dance +
  the rel-branch-side blank on subsequent patch dev-cycle starts,
  reusing `SqlUpgradeSkeletonMutator` via the new
  `MutatorContext::$fromVersion` extension. See G12 for the full
  patch-cycle bootstrap flow.

### G4 — No workflow invocation path for `--scope=master`  *(branch-cut prerequisite)*

**STATUS: SHIPPED 2026-07-01** as part of workstream 2's
openemr/openemr#12696 (merge commit `6513b487b6`). Reality diverged
mildly from the original G4 framing: rather than wiring
`VersionPhpMasterMutator` under a new invocation path of the existing
`openemr:release-prep --scope=master`, workstream 2 introduced a
sibling command `openemr:branch-cut` with its own mutator lists (see
G5's shipped note for the full command shape). `--scope=master` on
`openemr:release-prep` was formalized as release-time only in
workstream 3 Phase A; `VersionPhpMasterMutator` now runs from
`openemr:branch-cut --side=master` inside the branch-cut workflow.
Net effect for the master-side advance is the same as the original
design intent.

- **What:** The `openemr:release-prep` console command supports
  `--scope=master` for "post-cut version bump on master" via
  `VersionPhpMasterMutator`. But `release-prep.yml` only ever calls
  `--scope=rel`. No `scope` input on `workflow_dispatch` either.
- **Why I care:** When `rel-820` is cut from master in the future,
  master needs `version.php` advanced (e.g., 8.2.0-dev → 8.3.0-dev).
  Today this is purely manual or requires running the console command
  directly on a host checkout.
- **Design (folded into G5's branch-cut automation):** Don't add a
  `scope` input to `release-prep.yml`. Instead, a separate
  `branch-cut-automation.yml` workflow (G5) invokes the master-scope
  mutator as one of its steps when it fires on `on: create`. Keeps
  `release-prep.yml`'s scope narrow (rel-branch-only) and consolidates
  cut-time work into one place. The console command's `--scope=master`
  surface stays as-is for ad-hoc + manual fallback.
- **Status:** Implementation lives in workstream 2 (rel-820 cut
  readiness) of the migration plan. See G5 for the full automation
  design.

### G5 — No automatic trigger when `rel-NNN0` is cut  *(workstream 2 design)*

**STATUS: SHIPPED 2026-07-01** as workstream 2 / openemr/openemr#12696
(merge commit `6513b487b6`). Delivered the full design as scoped:
new `openemr:branch-cut` command + `.github/workflows/branch-cut-automation.yml`
(triggering on `create` for `rel-[0-9]*0` refs + `workflow_dispatch`
escape hatch) + 4 new mutators (`DockerUpgradeScaffoldMutator`,
`DockerfileOpenemrVersionMutator`, `TranslationFileCopyFromPriorRelMutator`,
`BranchCutReleaseTargetsMutator`) + tests, all in a single PR as
planned. Reality matched design; the mutator audit's "5 already exist,
4 new needed" split held up. Rabbit-fix follow-up shipped in
openemr/openemr#12709 (merge `8a01001a27`) — 3 Major items missed at
the initial merge (App-token permission scoping + `persist-credentials: false` on 3 checkouts in
the new workflow + `endsWith` gate tightening). First real end-to-end
production exercise was the rel-820 cut on 2026-07-02 (three earlier
attempts caught mutator-ordering and premature-draft issues; the
fourth attempt landed cleanly — see the refinement notes below).

- **What:** Cutting a new `rel-NNN0` branch is a manual git operation
  (`git push origin master:rel-NNN0`). Nothing fires automatically on
  this event to:
  - Advance master's `version.php` from `8.X.0-dev` → `8.X+1.0-dev`
  - Add the new rel-NNN0 row to `.github/release-targets.yml`
  - Rotate the `next` Docker tag from master to rel-NNN0
  - Add the new SQL upgrade skeleton + adjust the bridge file chain
  - Edit rel-NNN0's `docker/release/Dockerfile`
    (`ARG OPENEMR_VERSION=master` → `ARG OPENEMR_VERSION=rel-NNN0`)
- **Design (2026-06-27):** New workflow
  `.github/workflows/branch-cut-automation.yml` on master with:

  ```yaml
  on:
    create:
      # No path filter — `create` events fire per-ref-creation,
      # not per-file-change.
  ```

  Inside the job:
  - Check `github.event.ref_type == 'branch'` and `github.event.ref`
    matches `rel-[0-9]+0` (otherwise return early — only fires for
    actual rel-branch creation, not tags or other branches).
  - Derive target version from the branch name
    (`branch-to-version.php` already does this — extends to handle
    the freshly-cut case where no tag exists yet, returning the base
    version).
  - Open **two coordinated PRs** (same shape as the release-time
    partner PR pattern from G11):
    - **rel-NNN0-side**: small PR with the
      `docker/release/Dockerfile` ARG edit. CI overrides this via
      `--build-arg`, so it's cosmetic for local builds, but worth
      keeping consistent with branch identity.
    - **master-side**: version.php advance via
      `VersionPhpMasterMutator` (existing — see G4), add the rel-NNN0
      row to release-targets.yml via a new
      `AddReleaseTargetsRowMutator`, rotate `next` from master to
      rel-NNN0, add the SQL skeleton + bridge-file-rename dance via
      a new `SqlSkeletonAdvanceMutator`.

- **Interaction with `release-prep.yml` (conductor):** The conductor
  ALSO fires on the cut push (it has `on: push:` matching
  `rel-[0-9]*0`). On a freshly-cut rel-NNN0:
  - `branch-to-version.php('rel-NNN0')` returns the base version
    (e.g., `8.2.0` for rel-820, since no `v8_2_0` tag yet)
  - Mutators run, suggest 8.2.0 release-prep content
  - Opens `release-prep/rel-NNN0` draft PR

  This is **premature** — 8.2.0 isn't shipping at cut time. Two ways
  to handle:
  - **(a) Accept** the draft PR existing from day one; mostly inert;
    re-rendered on each push during the dev cycle. **Recommended**
    — small visual nuisance, low engineering cost.
  - **(b) Conductor suppresses** its first run after a cut event.
    Possible via a "cut-marker" file the cut workflow writes that
    the conductor checks. Adds non-trivial logic with edge cases.

- **Status:** Workstream 2 (rel-820 cut readiness). Tightly coupled
  with G4 (master-scope mutator wiring) — same workflow handles both.
  Implementation depends on whether the project has an upcoming rel
  cut event to use as the proving ground.

- **Refinement (2026-06-30) — concrete file inventory + mutator audit:**

  Concretely, at the cut of `rel-NNN0` (e.g., rel-820), the workflow
  opens **two coordinated PRs** with the following contents.

  **Both sides — docker upgrade scaffolding** (per PRs #12608/#12609 +
  `feedback_docker_upgrade_actions_mandatory.md` memory):
  1. Bump 3 docker-version files (currently `11` → `12` at rel-820 cut):
     `docker-version`, `docker/release/upgrade/docker-version`,
     `sites/default/docker-version`.
  2. Create `docker/release/upgrade/fsupgrade-(N+1).sh` as a stub; per-
     release work fills in the actual upgrade body before each ship.
  3. Update `docker/release/Dockerfile` to add `fsupgrade-(N+1).sh` to
     BOTH the `COPY upgrade/...` block AND the `RUN chmod 500 ...` block.

  **Rel-NNN0 side specific** (the new branch):
  4. Replace `contrib/util/language_translations/currentLanguage_utf8.sql`
     with the file contents from the most recent prior rel branch (for
     rel-820 cut, from rel-810). The file is ~250k lines; the bot fetches
     prior rel's blob via git, doesn't synthesize.
  5. In `library/globals.inc.php`: flip `allow_debug_language` default
     from `'1'` (dev) to `'0'` (production). The comment in-file
     spells it out: *"default = true during development and false for
     production releases."*
  6. In `docker/release/Dockerfile`: change `ARG OPENEMR_VERSION=master`
     to `ARG OPENEMR_VERSION=rel-NNN0`. Single-line surgical edit.

  **Master side specific** (next-dev advance):
  7. `version.php`: bump `$v_minor` (8.M.0-dev → 8.(M+1).0-dev), reset
     `$v_patch = '0'`, keep `$v_tag = '-dev'`.
  8. `src/RestControllers/OpenApi/OpenApiDefinitions.php`: bump the
     `#[OA\Info(version: '8.M.0')]` attribute to `8.(M+1).0`.
  9. `swagger/openemr-api.yaml`: regenerated from #8 via the existing
     `openemr:create-api-documentation` command.
  10. Create `sql/8_M_0-to-8_(M+1)_0_upgrade.sql` as a stub containing
      the "Comment Meta Language Constructs" big header (~150 lines of
      `--` comments documenting `#IfNotTable`, `#IfColumn`, etc.; no
      body).
  11. `.github/release-targets.yml`: add a new row for rel-NNN0
      (`docker_tags: 8.M.0,next`, `openemr_version_ref: rel-NNN0`),
      bump the master row's docker_tags (drop `next` if present + bump
      minor, e.g., `8.2.0,dev,next` → `8.3.0,dev`), drop any rows
      marked `unreleased: true` (covers the skip-line scenario; see
      below).

  **Mutator audit (2026-06-30) — most of this already exists:**

  | Mutator | Reusable as-is for cut? |
  | --- | --- |
  | `VersionPhpMasterMutator` | ✅ Already exists. Item #7 above. |
  | `OpenApiVersionMutator` | ✅ Already exists. Item #8. |
  | `SwaggerRegenMutator` | ✅ Already exists. Item #9. Runs AFTER OpenApiVersionMutator. |
  | `SqlUpgradeSkeletonMutator` | ✅ Already exists. Item #10. Reads "from" from version.php; "to" from target. |
  | `GlobalsIncMutator` | ✅ Already exists. Item #5. |
  | `DockerUpgradeScaffoldMutator` | **NEW** — items #1, #2, #3 (could be 1 mutator or split into 3). |
  | `DockerfileOpenemrVersionMutator` | **NEW** — item #6 (rel-side only). |
  | `TranslationFileCopyFromPriorRelMutator` | **NEW** — item #4 (rel-side only). Needs git fetch of prior rel's blob. |
  | `BranchCutReleaseTargetsMutator` | **NEW** — item #11. Sibling to G11's `PostReleaseTargetsMutator`; same line-based surgical-edit approach to preserve comments. |

  **Command + workflow shape:**

  - **New command** `openemr:branch-cut` (sibling to `openemr:release-prep`,
    not an extension of `--scope=master` — Phase A in G11 established
    `--scope=master` as release-time only). Takes `--target-version`,
    `--rel-branch`, `--prev-rel-branch`, internal `--side=rel|master`
    to pick mutator list. Each side has its own list:
    - `relSideMutators`: `[DockerUpgradeScaffoldMutator,
      DockerfileOpenemrVersionMutator, TranslationFileCopyFromPriorRelMutator,
      GlobalsIncMutator]`
    - `masterSideMutators`: `[DockerUpgradeScaffoldMutator,
      VersionPhpMasterMutator, OpenApiVersionMutator, SwaggerRegenMutator,
      SqlUpgradeSkeletonMutator, BranchCutReleaseTargetsMutator]`
  - **New workflow** `.github/workflows/branch-cut-automation.yml` on
    master. Triggers: `on: create:` filtered to `refs/heads/rel-[0-9]*0`
    via `github.event.ref_type == 'branch'` + regex match in a job
    `if:`. Plus `workflow_dispatch:` with `rel-branch` input for manual
    override/recovery. Mirrors Phase A's dual-checkout pattern: one
    job, two PRs opened via peter-evans against different branches.

  **Skip-line cut scenario (e.g., 8.1.1 skipped; rel-820 cut while
  rel-810 still exists but won't ship):** Maintainer pre-flags BOTH
  rel-810 rows with `unreleased: true` BEFORE the cut. Once both rel-810
  rows are unreleased, the `next` slot has no published owner, so master
  acquires `next` interim (master's docker_tags becomes `8.2.0,dev,next`).
  When the branch-cut workflow fires:
  - `BranchCutReleaseTargetsMutator` adds the rel-820 row with `8.2.0,next`
    (rel-820 takes the `next` slot from master).
  - Same mutator drops master's `next` (back to `8.3.0,dev`) and bumps
    minor.
  - Same mutator removes the `unreleased: true` rows uniformly (covers
    skip-line cleanup AND normal cut cases — no-op if none present).

  The "normal cut" path (rel-810 shipped 8.1.1, slot already shuffled
  by G11's PostReleaseTargetsMutator) produces an end-state identical to
  the skip-line path: master `8.3.0,dev`, new rel `8.M.0,next`. The
  mutator handles both cases uniformly without conditionals.

  **Goal for the implementation PR: ONE PR for the entire workstream 2**
  (new command + 4 new mutators + new workflow + tests). Keeps review
  surface manageable for OpenEMR admin review. Trade-off vs. splitting:
  a single coordinated PR is easier to reason about end-to-end (the
  pieces only make sense together) and reviewers don't have to mentally
  stitch together a half-shipped feature across multiple commits.

  **Conditional sequencing — resolved 2026-07-01 (revised):** 8.1.x is
  being skipped entirely — no 8.1.1 ship. Pre-cut posture landed in
  openemr/openemr#12712 (both rel-810 rows marked `unreleased: true`,
  `next` moved to master interim). rel-820 cut becomes the first
  end-to-end exercise of branch-cut automation AND (subsequently) of
  the paired release-prep + release-finalize conductor (at 8.2.0 ship
  from rel-820). Workstream 3 Phase B (cherry-pick to rel-810) is
  unnecessary — rel-820 inherits all three automations in-place.

<a id="g5-refinement-2026-07-02"></a>
- **Refinement (2026-07-02) — first production exercise:**

  The rel-820 cut on 2026-07-02 was the first end-to-end production
  exercise of branch-cut alongside the release-prep + release-finalize
  pair. It took **three attempts and three rounds of fixes** before
  landing clean on attempt four. The bugs were meaningful — worth
  cataloging so future exercises benefit.

  **Round 1** (fix PRs #12722 + cherry-pick #12723; #12724):
  - `--skip-globals` missing from both `branch-cut-automation.yml` and
    `patch-prep-automation.yml` CLI invocations of the Symfony console
    command — caused `mysqli_query` bootstrap error on every run.
  - `release-prep.yml` had `paths-ignore: docs/**` which filtered
    the conductor out at cut time whenever master's tip was a
    docs-only PR (as it was on 2026-07-01 for #12721). Removed —
    the conductor now fires on every push, and peter-evans's
    `pull-request-operation=none` signal suppresses downstream
    consumer dispatch when no diff.

  **Round 2** (fix PR #12731 — 5 mutator surface fixes):
  - `DockerUpgradeScaffoldMutator`: `fsupgrade-(N+1).sh` is now a
    **full copy** of the prior file with 5 header lines substituted
    (docker versions + priorOpenemrVersion), not a bare stub. Preserves
    the previous release's upgrade body byte-for-byte for per-release
    refinement.
  - `PostReleaseTargetsMutator`: early-return / no-op when the target
    rel branch has no live row in release-targets.yml (avoids
    incorrectly trying to slot-shuffle rows that don't exist yet at
    premature-draft time).
  - `ReleasePrepCommand`: dropped `GlobalsIncMutator` from the
    release-prep rel-side list. Branch-cut owns that flip; running it
    again at release-prep time is redundant and hides "did branch-cut
    merge?" behind mutator idempotency.
  - `DockerComposeProductionMutator`: swap the tag only. No
    `--image-digest`, no `@sha256:...` output. At release-prep time
    the release image doesn't yet exist in Docker Hub (tag→build fires
    only after release-prep merges), so there is no valid digest to
    pin — chicken-and-egg. Any existing `@sha256:...` suffix on the
    source line is dropped.
  - `MutatorContext::$imageDigest` removed entirely (was unused after
    the digest handling was dropped).

  **Round 3** (fix PR #12735 — 2 mutator fixes + PR template audit):
  - `SqlUpgradeSkeletonMutator`: no more double trailing newline in
    the generated skeleton output.
  - `DockerUpgradeScaffoldMutator`: `priorOpenemrVersion` derivation
    now scans `sql/*_upgrade.sql` for the highest LEFT-side version
    at branch-cut time, with `MutatorContext::$fromVersion` override
    for patch-prep (where version.php has already been bumped past
    the anchor). A `priorOpenemrVersion < target` invariant defends
    the derivation — mutator ordering bugs (e.g.,
    `SqlUpgradeSkeletonMutator` running before this one and inflating
    the sql-scan result to the target version) now throw loudly
    rather than silently producing wrong scaffolding.
  - PR body templates audited for stale content: 4 of the 6
    templates (branch-cut-rel, branch-cut-master, patch-prep-rel,
    patch-prep-master) updated to remove "stub" language, describe
    the 5-line substitution shape, note `priorOpenemrVersion`
    derivation, and expand merge-order guidance. release-prep +
    release-finalize templates had no drift.
  - Coderabbit follow-up on #12735 hoisted validation before
    destructive writes for atomicity.

  **Attempt 4 (clean):** All three PRs opened correctly —
  branch-cut rel-side #12743, master-side #12744, release-prep
  #12742. Merging rel-side #12743 re-fired the conductor and
  auto-updated release-prep #12742. Merging master-side #12744 wired
  master's release-targets.yml row for rel-820, kicking off:
  docker-release-orchestrator, notify-release-targets-changed,
  demo_farm auto-derive, and dockerhub-readme-push. All fired cleanly.
  - Docker Hub: `openemr/openemr:8.2.0` + `next` + `8.2.0-2026-07-02`
    with OCI `revision: rel-820`; `8.3.0` + `dev` + `8.3.0-2026-07-02`
    with `revision: master`.
  - Dockerhub README refreshed.
  - `demo_farm_openemr#168` auto-derive reconciliation PR opened cleanly.
  - release-finalize PR pending — will materialize on next natural
    push to rel-820 (the "release-finalize doesn't auto-refresh on
    master pushes" gap called out in the Lifecycle section of
    `release-automation-plan.md` is real but not blocking; dev
    cycle pushes to the rel branch happen naturally).

  **Takeaway:** Mutator ordering matters and is now defended by the
  `priorOpenemrVersion < target` invariant. The premature-draft
  design worked as documented — accepted tradeoff, zero external
  noise. Three rounds of fixes is not ideal but each round caught
  something real that would have bit at some future exercise.

### G6 — demo_farm_openemr's production-demo + flex-image mappings are manually maintained

**STATUS: SHIPPED 2026-06-28.** Bot operational end-to-end. Demo_farm PRs: #135 (scaffold + dry-run), #138 (write + auto-PR mode), #141 (atomic flip retiring `bump-tag.yml` + `tools/release/` PHP toolchain), #142 (printf-dash bash bug fix), #143 (first real bot-produced reconciliation PR — `rel-704/800/810` col-3 tag-pin transitions). Sibling infra: #136 (dependabot github-actions weekly), #139 (shellcheck workflow with ratchet `.shellcheckrc`), #140 (issue tracking first ratchet: SC2115 rm-rf guard, 5 sites in demo_build.sh). Cross-repo dispatch event: openemr-devops#846 (canonical `release-targets-changed` event in dispatch.schema.json), openemr/openemr#12657 (vendored schema + `EVENT_RELEASE_TARGETS_CHANGED` + DispatchDataBuilder case + `.github/workflows/notify-release-targets-changed.yml` firing on push to release-targets.yml). Bonus phpstan CI cleanup: openemr#12658 (COMPOSER_AUTH band-aid for the wkhtmltopdf 429 flake) + openemr#12659 (real fix: dropped vestigial `Remove Rector` step — empirically verified phpstan output is byte-identical with rector installed vs removed).

**Bot behavior now:** daily 07:00 UTC + `repository_dispatch types=release-targets-changed` (immediate on upstream push) + manual `workflow_dispatch` (mode=reconcile|dry-run). On diff: force-push stable branch `auto-derive/reconciliation` + open/update PR. On no-diff: close any open reconciliation PR + delete remote branch. Stable-branch design = at-most-one bot PR open at any time; bot updates the same PR across days rather than spamming new ones.

**G6 shipping notes (lessons worth keeping):**

1. **Vendor sync dance is required when the canonical dispatch schema changes.** The dispatch.schema.json canonical lives in openemr-devops; openemr/openemr (and previously demo_farm via tools/release/) vendor it. Adding a new event required a devops PR (#846) BEFORE the openemr-side PR (#12657) could clear the check-vendored-contract drift check that #12619 wired into openemr CI. The check-vendored test fixtures under `tests/fixtures/vendored/good/` + `good-overrides/` also need re-sync — they're byte-identical copies of the canonical and break if you forget.

2. **The phpstan flake had a real root cause.** `composer remove` triggers full dep resolution which re-probes every `repositories.type=vcs` URL in composer.json. The wkhtmltopdf-openemr vcs entry is from 2021, isn't required by any package, but Composer probes it every time. GitHub's secondary rate limit on `/repos/.../commits/<sha>` fires on the burst. Other openemr workflows do `composer install` (reads lock, no probes) — phpstan was uniquely affected. Real fix: drop the Remove Rector step entirely (modern rector + phpstan don't interfere anymore, empirically verified byte-identical output).

3. **bash printf with format starting with `-` aborts with "invalid option".** Caught in the wild by #142 when the scheduled bot run first hit the diff-path code: `printf '- bullet\n'` is parsed as printf trying to take a `-` (dash-space) option. Fix: `printf '%s\n' '- bullet'`. Worth grepping for in any new shell-heredoc workflow.

4. **For PR triggers, GitHub Actions uses the workflow file from the PR's HEAD branch, not master.** So workflow fixes that land in master don't help open PRs until they rebase. Forced this dance for #12657: rebase to pick up #12658 → still failed (same flake) → land #12659 → rebase again → passed.

- **What:** Two pieces of state in `openemr/demo_farm_openemr` need
  to track openemr/openemr's release state but currently don't have
  any cross-repo sync:
  - **`ip_map_branch.txt` production rows** (`branch_tag=tag`,
    cluster `five`/`five_a`/`five_b`) — pinned at a specific release
    tag. `bump-tag.yml` advances these for patch releases on the
    same minor line (e.g., v8_0_0_3 → v8_0_0_4), but cross-minor
    seeding (e.g., the eventual v8_0_0_3 → v8_1_1 cutover) is a
    manual #111-style PR.
  - **`docker/scripts/demoLibrary.source` `startDemoWrapper`
    case statement** — maps each cluster to a flex base image
    (e.g., `flex-3.22-php-8.4`). Should match the corresponding
    rel branch's `docker/release/Dockerfile` ARGs (ALPINE_VERSION
    + PHP_VERSION) in openemr/openemr, so demo runtime matches
    production runtime. Currently has no cross-repo sync; manual
    maintenance only.
- **Concrete drift example (2026-06-23):** Cluster `five` carried
  `flex-3.23-php-8.5` (rel-810's Dockerfile combo) for the entire
  pre-#111 v8_0_0_3 era + the post-#133 v8_0_0_3 era, when
  rel-800's Dockerfile is actually 3.22 + 8.4. demo.openemr.io ran
  v8_0_0_3 source on a newer runtime than the released image.
  Closed by demo_farm_openemr#134.
- **Why this matters:** demo consumers see the "production demo"
  image as representative of what they'd deploy themselves
  (`docker pull openemr/openemr:8.0.0.3`). Runtime drift between
  the demo and the actual release undermines the demo's
  representativeness. Same concern for rel-810 / rel-704 dev demos
  if their flex-image mapping drifts from their rel branch's
  Dockerfile combo.
- **The auto-generation vision** (per maintainer, 2026-06-23,
  refined 2026-06-27): the recent demo_farm reorg to consolidate
  around flex docker bases (vs the prior per-version base images)
  was deliberate preparation for this. **Goal: auto-derive the
  entire `ip_map_branch.txt` + `demoLibrary.source`
  `startDemoWrapper` case statement from upstream openemr/openemr
  state via a daily reconciliation script** — with a single hand-
  curated "Miscellaneous" section reserved for non-standard demos
  that don't fit any derivable pattern.

  **Reconciliation, not from-scratch render.** Cluster identity is
  sticky across runs because each cluster name maps to a subdomain
  (e.g., `eight` → `eight.openemr.io`) that's referenced from
  external surfaces (wiki, social, mail). Reassigning a cluster's
  meaning breaks those external references. The bot reads the
  CURRENT `ip_map_branch.txt` as state, applies a reconciliation
  diff against the desired state computed from upstream, and writes
  the new file preserving cluster→subdomain stability.

  **Per-input source map:**

  | Input | Read from | Per-branch or master-only |
  |---|---|---|
  | `release-targets.yml` (list of rel branches, latest holder, `unreleased` flags) | openemr/openemr **master** | master-only (file is master-authoritative) |
  | `docker/release/Dockerfile` (ARGs for ALPINE + PHP) | openemr/openemr each rel branch + master | **per-branch** (each branch's Alpine/PHP can drift independently) |
  | Integration-tests workflow (supported PHP matrix) | openemr/openemr **master** | master-only |
  | Current `ip_map_branch.txt` + `demoLibrary.source` | demo_farm_openemr **master** | current-state read for reconciliation |

  **Section ownership matrix:**

  | Section | Cluster identity | Branch/tag | Flex image |
  |---|---|---|---|
  | **Production** (five + aliases) | fixed | derived from latest holder's `openemr_version_ref` | from latest holder's Dockerfile ARGs |
  | **Up-for-grabs** (four + aliases) | fixed | **preserved** (community claims as overrides) | from **master's** Dockerfile, always (independent of any claim) |
  | **Master demos** | sticky from prior state; new from parked | derived (master) | master's Alpine + the cluster's assigned PHP |
  | **Release demos** | sticky from prior state; new from parked | derived (rel branch name) | from the assigned rel branch's Dockerfile ARGs |
  | **Parked** | dynamic (overflow + retired-from-active) | preserved from when active | preserved |
  | **Miscellaneous** | hand-curated | preserved | preserved (bot never touches) |

  **Cluster count derivation:** counts derive from the current
  per-cluster state (preserves the production=3, up-for-grabs=3,
  rest=2 pattern naturally). Default 2 for newly-assigned clusters
  (which only happens in dynamic categories — master demos +
  release demos).

  **Reconciliation algorithm (high-level):**

  1. Read inputs (upstream openemr/openemr + current demo_farm state)
  2. Validate upstream: **exactly one** non-unreleased row carries
     `latest` — else **FAIL LOUD** (this should never happen; if it
     does, surface immediately rather than fall back)
  3. Parse current `ip_map_branch.txt` → cluster→{section, branch,
     branch_tag, count, ...} map
  4. Compute desired cluster assignments per section:
     - Production / Up-for-grabs: fixed cluster identities; branch
       per the section's derivation rule
     - Master demos: for each supported PHP, find sticky cluster or
       take from parked; PHPs retired upstream → matching cluster
       moves to parked
     - Release demos: for each non-latest non-unreleased rel branch,
       find sticky cluster or take from parked; branches dropped
       from release-targets.yml → matching cluster moves to parked
     - Parked: bench (overflow)
     - Misc: preserved verbatim
  5. For each cluster, derive row + flex image per section rule
  6. Diff vs current; PR if diff

  **Triggers:**

  - **Scheduled (daily cron)** at `0 7 * * *` UTC (1h after
    openemr's docker-release-orchestrator at 06:00). The
    load-bearing trigger — catches everything (manual Dockerfile
    edits, CI matrix changes, anything not announced via dispatch).
    Self-healing.
  - **`repository_dispatch`** on `openemr-tag`,
    `openemr-rel-cut`, `openemr-rel-update`: eager updates so the
    demo doesn't lag a full day after a release. Optional
    optimization — daily cron alone is functionally sufficient.
  - **`workflow_dispatch`**: manual recovery + dry-run testing
    (optional `dry_run` flag).

  Net behavior: any upstream change that affects what demo_farm
  should publish gets caught + PR'd automatically (eagerly via
  dispatch when possible, falling back to daily cron). Maintainer
  reviews + merges the PR (review-gated, not auto-merge — same
  posture as `bump-tag.yml`'s current behavior). Hand-edits to the
  misc section stay safe (bot never touches it).

  **Edge cases to handle explicitly:**

  - **Parked bench empty when a new cluster is needed** (rel-820
    cuts, no parked cluster available) → **fail loud**, asking
    maintainer to add a parked cluster first. Don't invent cluster
    names — that would break the cluster→subdomain stability
    contract.
  - **`unreleased: true` rows** in release-targets.yml → skipped
    when deriving release demos (this is the demo_farm-side
    consumer the openemr/openemr#12656 PR description tracks).
  - **No `latest` holder** in release-targets.yml → fail loud (per
    Validate step). Should never happen.
  - **Dockerfile ARG parsing fails** (regex doesn't match, ARG
    removed) → fail with clear error pointing at the source file +
    line.
  - **CI matrix workflow not found** at the expected path → fail
    with clear error; don't silently default to a wrong PHP list.
  - **Misc section markers missing** in current ip_map_branch.txt
    → assume empty misc; surface a warning so the maintainer can
    fix the section markers.

  **Implementation language:** Bash + `yq` + `curl` + `awk`. Data
  manipulation isn't complex enough to justify Python/PHP/Node
  infrastructure; demo_farm's existing tooling is bash; keeps
  contributor barrier low + repo self-contained.

  **Coordination boundary with workstreams 2 + 3:** the new bot
  consumes `release-targets.yml` state; the conductor's release-
  time partner PR (G11) + branch-cut automation (G5) produce it.
  No tight workflow-level coupling — they're decoupled via the
  data file. When workstream 3's partner PR mutates
  `release-targets.yml`, the demo_farm bot picks up the change on
  its next run (daily cron or eager dispatch).

  **Three-PR scaffolding plan:**

  1. **PR #1 on demo_farm:** scaffold the bot + sticky-
     reconciliation logic in dry-run mode. Outputs a diff artifact
     on PRs/schedule. No live PR yet — just renders + compares.
     Verifies the algorithm end-to-end before going live.
  2. **PR #2 on demo_farm:** open PR on diff. Force-push pattern to
     a `release-auto-update` branch + peter-evans-style PR
     open/update. Concurrency lock to prevent races. First real
     auto-PR.
  3. **PR #3 on demo_farm: atomic flip — wire dispatch consumers
     + retire prior automation.** Single PR coordinates:

     **Add:**
     - Eager `repository_dispatch` consumers on the new bot's
       workflow (openemr-tag / openemr-rel-cut / openemr-rel-update)
     - `unreleased: true` skip on release-targets.yml rows (the
       demo_farm-side consumer of the openemr/openemr#12656 marker)

     **Delete:**
     - `.github/workflows/bump-tag.yml` (109 lines) — functionally
       subsumed by the new bot's Production-section reconciliation,
       which is richer (also handles release demos, master demos,
       parked, flex images)
     - `tools/release/src/IpMapBumper.php` — the PHP class
     - `tools/release/bin/bump-ip-map.php` — the CLI entry
     - `tools/release/tests/IpMapBumperTest.php` — the tests
     - `tools/release/Taskfile.yml`, `phpunit.xml.dist`, `phpcs.xml`,
       `phpstan.neon`, `rector.php`, `composer.json`,
       `composer.lock`, `.gitignore` — the entire PHP toolchain
       scaffolding (only used by IpMapBumper today; the new bot is
       bash so doesn't need it). Future bash tools live in their
       own dir (e.g., `tools/auto-derive/`); future PHP tools (if
       ever) re-scaffold their own project.

     **Net:** ~200 LOC + ~10 config files deleted; ~50 LOC added
     to the new bot's workflow for the dispatch wiring.

     **Why atomic** (single PR vs separate "wire then retire"):
     - Retiring `bump-tag.yml` BEFORE PR #3 → gap window where
       openemr-tag dispatches don't update demo_farm (production
       demo lags real release)
     - Retiring AFTER PR #3 → both workflows fire on every
       openemr-tag dispatch → race condition on `ip_map_branch.txt`
       writes
     - Atomic → one dispatch consumer running at all times, clean
       cutover
- **Historical manual checklist** (superseded by the shipped
  demo_farm reconciliation bot — see STATUS block above; kept as
  fallback recovery procedure for the case where the bot is
  disabled or the auto-derive PR needs a manual override):
  1. Identify the target tag (e.g., `v8_0_0_3`) and the rel
     branch it lives on (e.g., rel-800).
  2. Read that rel branch's `docker/release/Dockerfile` to find
     `ARG ALPINE_VERSION=` and `ARG PHP_VERSION=`.
  3. Update the cluster's flex-image in
     `demoLibrary.source::startDemoWrapper` to match
     (`openemr/openemr:flex-<alpine>-php-<php>`).
  4. Land the ip_map_branch.txt change + the demoLibrary.source
     change together (or in coordinated PRs back-to-back).
- **Status:** Not migration-blocking. Captured as a candidate
  cross-repo automation for the broader release-mechanism work.
  Could land as a phase in (or after) the release-mechanism
  migration, since it depends on the same dispatch + scheduled-
  workflow patterns.

### G7 — Conductor tooling drift on pre-820 rel branches  *(discovered live 2026-06-23)*

- **What:** The release-prep conductor's PHP tooling +
  workflows under `src/Release/`, `tools/release/`, and
  `.github/workflows/release-prep.yml` (+ `ship-release.yml`,
  related validators) live on EACH branch independently and run
  from whatever's checked into the branch where the workflow
  fires. Drift between master and rel-810/800/704 silently
  produces subtle wrong behavior — including stale logic in
  contexts where master has bug fixes that were never
  backported.
- **Concrete bug exposed 2026-06-23** (openemr/openemr#12611):
  rel-810's `BranchVersionResolver::branchToVersion()` was
  the OLD static form that decomposed the branch name without
  walking tags, returning `8.1.0` for `rel-810` regardless of
  the existing `v8_1_0` tag. Master's version (instance-based,
  walks annotated `v<MAJOR>_<MINOR>_<PATCH>` tags, returns
  next patch) was never backported. Surface: every rel-810
  push since 8.1.0 shipped has dispatched the conductor with
  `VERSION=8.1.0`. No-op until rel-810 HEAD's content diverged
  from 8.1.0 content (which happened with P3 of the 8.1.1
  prep), then mutators rewrote the release-prep branch with
  wrong content. Recovery: surgical backport in #12611 (just
  `BranchVersionResolver` + `branch-to-version.php`).
- **Why this matters (for rel-810 only):** The surgical fix
  unblocks 8.1.1 but doesn't address the structural drift.
  Other parts of the conductor (mutators, dispatcher logic,
  validator workflows) may have similar latent bugs on rel-810
  that haven't fired yet. Each future per-release cycle on
  rel-810 (8.1.2, 8.1.3, ...) carries discovery risk.
- **Why this is only on pre-820 rel branches:** rel-820 and
  later are cut from current master, so they inherit current
  conductor at cut time. The drift problem is bounded to
  rel-810, rel-800, rel-704 — branches that pre-date the
  conductor's rapid iteration on master.
- **Scope decision (2026-06-23, per maintainer):** rel-800 and
  rel-704 will **not** get backports. Both branches will rotate
  out (no future releases planned on either), so latent drift
  bugs there will never fire. G7 work scopes to rel-810 only.
  If a need ever surfaces to ship from rel-800 or rel-704
  before they're retired, that triggers a per-branch surgical
  backport at that time, not preemptive sync now.
- **The fix (rel-810 only):** Sync the following from master to
  rel-810 as a single coherent PR:
  - `tools/release/src/` — all conductor PHP classes
  - `tools/release/bin/` — all CLI wrappers
  - `.github/workflows/release-prep.yml` — conductor workflow
  - `.github/workflows/ship-release.yml` — finalize job (if
    present on rel branches)
  - Any conductor-related validator workflows
    (`docker-validate-release-targets.yml`, etc. — audit
    which ones rel branches need)
  - `composer.json` / `composer.lock` — if conductor adds new
    deps (compare against current rel-810 state)

  Audit each piece for rel-applicability: some master-scope
  mutators (e.g., `SqlUpgradeSkeletonMutator`, `--scope=master`
  paths) are master-only by design — they can ship to rel
  branches harmlessly (just never fire) or be excluded from
  the sync. Cleaner to ship as-is for parity, accept harmless
  unused code.
- **Risk:** Bigger PR surface = bigger chance of "finds yet
  another rel-vs-master drift bug during review". Recommend
  doing this when there's no active release-prep in flight on
  rel-810 (to avoid coordinating in-flight mutations with the
  sync PR).
- **Status:** Captured for follow-up. Surgical fix #12611
  unblocks 8.1.1. Full rel-810 sync recommended after 8.1.1
  ships and before the 8.1.2 cycle.

### G8 — No automated regression test for conductor resolvers  *(complements G7)*

- **What:** `BranchVersionResolver`, `derivePrevious`,
  `DispatchDataBuilder`, and the other PHP classes under
  `tools/release/src/` have no isolated PHPUnit coverage that
  exercises them against realistic input fixtures. A bug like
  the static-`branchToVersion()` off-by-one (#12611) ships
  silently because nothing catches "returns wrong version
  for `rel-810`" before the conductor actually fires in
  production.
- **Why this matters:** Conductor logic is high-blast-radius
  per-execution (every misfire dispatches to 3 consumer repos
  + force-pushes a release-prep PR), so the cost of a bug
  reaching production is much higher than per-feature code.
  The class boundaries are clean (DI via constructor, no DB,
  no I/O beyond `Symfony\Process` against a git dir), so
  testing them is low-friction — set up a temp git repo with
  realistic tags, instantiate the resolver, assert.
- **Concrete test surface (BranchVersionResolver as canonical
  example):**
  - `branchToVersion('rel-810')` against tags `[v8_0_0_3,
    v8_1_0]` → `8.1.1`
  - `branchToVersion('rel-810')` against tags `[]` (no
    releases yet) → `8.1.0`
  - `branchToVersion('rel-800')` against tags `[v8_0_0,
    v8_0_0_1, v8_0_0_2, v8_0_0_3]` → `8.0.4`
  - `branchToVersion('rel-810')` ignoring lightweight tags
    `v8_1_0-test.abc` (must be filtered by annotated-only
    check)
  - `branchToVersion('master')` → throws InvalidArgumentException
  - `previousRelease('8.1.1')` against tags `[v8_0_0_3,
    v8_1_0]` → `8.1.0`
- **Bonus benefit when combined with G7:** running the same
  test suite on rel-810's CI catches future drift
  *automatically* — if rel-810's `BranchVersionResolver`
  diverges from master's expected behavior, the test fails
  on the next push, surfacing the drift before it causes
  production damage. (Per the G7 scope decision, rel-800 +
  rel-704 are out of scope — they won't get the tests
  either since they won't get future releases.)
- **Status:** Follow-up. Adding the tests on master is the
  natural first step; the G7 rel-810 sync would carry them
  along as part of the broader tooling backport.

### G9 — `release-docs/<version>` PRs on website-openemr don't supersede across version changes

- **What:** The release-docs workflow on website-openemr
  uses `release-docs/<version>` as the head branch name (e.g.,
  `release-docs/8.1.0`, `release-docs/8.1.1`). When the
  conductor's resolved `VERSION` changes (e.g., from a buggy
  `8.1.0` to a corrected `8.1.1`), the workflow opens a
  *new* PR at the new branch and leaves the prior PR + branch
  orphaned. peter-evans only updates in place when the head
  branch name matches.
- **Concrete instance (2026-06-23):** During 8.1.1 release
  prep recovery, the BranchVersionResolver bug (G7, #12611)
  caused two cycles of dispatch:
  - First cycle: VERSION=8.1.0 → updated existing
    `release-docs/8.1.0` PR #142 (originally created for the
    real 8.1.0 prep weeks earlier)
  - Second cycle (after #12611): VERSION=8.1.1 → opened new
    `release-docs/8.1.1` PR #160
  - PR #142 left orphaned; needed manual close as cleanup
- **Why this matters:** Pattern repeats on every rel branch's
  per-release cycle. PR #142's stale 8.1.0 entry will recur
  as N stale PRs over time (one per version bump cycle).
  Each requires a maintainer to know "this is superseded,
  close it" — repeatable toil, easy to forget.
- **Two possible fixes:**
  - **A. Auto-close on supersede:** when the workflow opens
    a new `release-docs/<version>` PR, check for prior open
    PRs with the `release-docs/<other-version>` head pattern
    targeting the same `rel-*` branch (or the same conductor
    dispatch source), close them with a "superseded by
    #<new-PR>" comment.
  - **B. Per-rel-branch head naming:** match the
    `release-prep/rel-810` pattern used by openemr/openemr's
    conductor. Use `release-docs/rel-810` as the head branch,
    so the same PR updates in place across version cycles
    (peter-evans flow). PR title encodes the version
    (rewrites on each run via the `title:` input). One PR
    per rel branch, never orphaned.
- **Recommendation:** Option B is structurally cleaner — it
  removes the orphaning by design rather than papering over
  it. It also makes the website-openemr side match the
  openemr/openemr release-prep PR pattern, reducing per-system
  cognitive load for maintainers.
- **Status:** Follow-up. Discovered 2026-06-23 during 8.1.1
  prep recovery; manual close of PR #142 is the one-time
  cleanup until the underlying pattern changes.

### G10 — Reusable workflows as a replacement for the byte-identical canary system on the docker pipeline  *(future consideration)*

- **What:** The docker pipeline today keeps workflow files,
  config, and the composite action byte-identical across
  master + rel-810/800/704 via the canary trio
  (`validate-byte-identical.yml` + `sync-byte-identical.yml`
  + `validate-byte-identical.sh`) and the FILES_ALL config
  (8 entries). Auto-sync opens `sync-byte-identical/rel-*`
  PRs to mirror master's changes; canary validates each PR
  before merge.
- **Alternative pattern:** GitHub reusable workflows would
  let master own the *real* implementation files
  (`docker-build-release-impl.yml`,
  `docker-test-core-impl.yml`,
  `docker-test-release-impl.yml`); rel branches would carry
  only thin caller stubs (`~10 LOC`) invoking master's impl
  via `uses: openemr/openemr/.github/workflows/...-impl.yml@master`.
  Composite actions + config files (`test-actions-core`,
  `.github/docker/compose.yml`) are already cross-branch
  referenceable today; impl-on-master would consume master's
  copies directly without canary syncing.
- **What gets deleted under reusable-workflow model:**
  - `sync-byte-identical.yml` workflow
  - `validate-byte-identical.yml` workflow
  - `validate-byte-identical.sh` extracted script
  - `validate-byte-identical-config.yml` (FILES_ALL config)
  - The 5-classification-case state machine
    (identical/add/update/delete-as-rename/demote-skip)
  - The entire `sync-byte-identical/rel-*` PR stream
  - ~hundreds of LOC + canary trio infrastructure
- **What stays:**
  - Per-branch files that legitimately differ
    (`docker/release/Dockerfile` with branch-specific ARGs)
  - A *micro*-canary covering the thin caller stubs
    themselves (~3-5 files) — they still need byte-identity
    across branches, but the surface shrinks dramatically
- **Tradeoffs:**
  - ✅ Drift eliminated by construction (same benefit as
    proposed for release-mechanism — see migration doc)
  - ✅ Master bug fixes apply to rel branches immediately,
    no per-branch sync PR review cycle
  - ✅ Per-rel-branch PR queue shrinks significantly
  - ❌ **Replacing-what-isn't-broken.** Canary system is
    production-validated end-to-end with all 5 cases handled
    correctly under real load.
  - ❌ Slightly worse for ad-hoc inspection (`cat` on a
    rel-branch workflow shows a stub, not the real logic)
  - ❌ Lose the per-branch "override" flexibility if it's
    ever needed (today's `demote-skip` classification case
    would require editing the caller's `uses:` ref)
  - ❌ Decomposition cost: caller/impl split per workflow,
    caller stubs to each rel branch, canary careful retirement
- **Why canary was chosen originally:** the workflows
  already existed and ran on rel branches via copy-paste
  before canary was built. Adding canary was a low-disruption
  "freeze the current state" answer; restructuring to
  caller+impl would have been a parallel rewrite. Once
  canary worked, no pressure to revisit.
- **Status:** Not urgent. Defensible engineering decision
  either way given canary works. Natural time to revisit:
  when a "this would have been easier with single-source-of-
  truth" moment hits the docker side (something like #12611
  but for docker). Or as part of a broader "all
  cross-branch-shared workflows use reusable-workflow pattern"
  consistency pass after the release-mechanism migration
  adopts the pattern (see migration doc's pre-Phase-1 decision
  on reusable workflows).

### G11 — Post-release release-targets.yml updates are manual  *(workstream 3 design)*

**STATUS: PHASE A SHIPPED 2026-07-01** as openemr/openemr#12662
(merge commit `abb1e2d940`). Delivered as scoped: new
`PostReleaseTargetsMutator`, `MutatorContext::$relBranch` extension,
`ReleasePrepCommand --rel-branch` option + master mutator list,
conductor workflow extension opening the paired
`release-finalize/<rel-branch>` PR against master. Reality matched
plan. Phase B (originally scoped as cherry-pick to rel-810 for the
8.1.1 ship) is moot — 8.1.x was abandoned and rel-820 became the
first rel branch running Phase A end-to-end; the Phase A landing on
master before rel-820 was cut removed the cherry-pick requirement.
Auto-merge of the master partner PR on `openemr-tag` remains
deferred; for shipped releases so far the maintainer marks Ready +
merges manually after the tag fires.

- **What:** After a rel-branch ships (e.g., 8.1.1 ships from
  rel-810), `.github/release-targets.yml` on master needs three
  coordinated edits that no automation produces today:
  - **Pin the rel branch's `openemr_version_ref` to the new tag**
    (e.g., `rel-810 → v8_1_1`). Stops daily builds from tracking
    the rel branch tip; locks them to the immutable tag content.
  - **Slot shuffle across rows** (per the slot-promotion model
    now documented in `RELEASE_PROCESS.md` — the treatment
    previously lived in this doc, see the "Docker Hub tag model +
    `openemr_version_ref` pattern" pointer below):
    - The newly-shipped rel branch promotes its `next` tag →
      `latest` (e.g., `rel-810: 8.1.1,next → 8.1.1,latest`).
    - The previous `latest` holder drops it (e.g.,
      `rel-800: 8.0.0,8.0.0.3,latest → 8.0.0,8.0.0.3`).
    - `next` moves to the next upcoming-stable owner — to a
      newly-cut rel branch if one exists, else back to master
      (e.g., `master: 8.2.0,dev → 8.2.0,dev,next`).
  - **Drop the unreleased placeholder row** for the same rel
    branch (per the multi-row mechanism added in
    openemr/openemr#12656). If the multi-row was set up for
    the in-dev publish-prior-stable case, the prior-version row
    becomes redundant once the new version ships and gets removed.

  Today: P6 in the canonical 8.1.1 release sequence is purely
  manual — operator opens the PR by hand after the tag is created.

- **Design (2026-06-27):** Extend the conductor (or add a sibling
  workflow firing on the same triggers) to open a SECOND PR —
  `release-finalize/<rel-branch>` — on **master**, paired with
  the existing `release-prep/<rel-branch>` PR on the rel branch.
  The second PR carries the post-release release-targets.yml
  mutations + dropping the unreleased placeholder.

  **Lifecycle:**
  1. Conductor fires on push to rel-810 → opens BOTH
     `release-prep/rel-810` (on rel-810) AND
     `release-finalize/rel-810` (on master) as drafts.
  2. Maintainer marks both Ready.
  3. ship-release.yml merges conductor PR → tag fires →
     openemr-tag dispatch consumer either auto-merges the master
     partner PR, or marks it Ready for manual merge.
  4. Optional: master partner PR has a guard refusing to merge if
     the tag doesn't exist yet (mirrors the docs-first refusal
     pattern in ship-release.yml).

- **What gets implemented:**
  - New mutator: `PostReleaseTargetsMutator` (computes the slot
    shuffle, ref pin, and unreleased-row drop in one pass).
  - Conductor extension: opens the second PR via peter-evans
    against master.
  - openemr-tag consumer extension: after the tag fires, marks
    `release-finalize/<rel-branch>` Ready and/or auto-merges it.

- **Status:** Workstream 3 (per-release-on-rel-branch
  optimization). Tightly coupled with the broader release-cycle-bot
  for P1-P4 automation.

- **Phase A refinement (2026-06-28; shipped 2026-07-01 as PR #12662):**
  Sliced the work into master-side and rel-branch-side cherry-pick.
  Phase A scope (what actually shipped):
  - **New mutator** `PostReleaseTargetsMutator` at
    `src/Common/Command/ReleasePrep/Mutator/`. Implements existing
    `MutatorInterface` (`name()`, `apply(MutatorContext): MutatorResult`).
    Operates on `.github/release-targets.yml`. Performs the three
    coordinated edits (pin / slot shuffle / drop placeholder)
    idempotently — re-running on already-mutated input yields no
    diff.
  - **`MutatorContext` extension**: add `?string $relBranch` property.
    Existing mutators ignore it; PostReleaseTargetsMutator needs it
    to know which branch's row to mutate. The extension is also
    forward-useful for workstream 2's branch-cut mutators.
  - **ReleasePrepCommand extension**: add `--rel-branch` CLI option
    plumbed through to context. Register `PostReleaseTargetsMutator`
    as the sole entry in the `masterMutators` list. Document
    `--scope=master` as **release-time only**; the existing
    `VersionPhpMasterMutator` stays as a class but is **not in any
    wired list** — workstream 2 (G4) will introduce a separate
    branch-cut workflow + invocation path for it.
  - **Conductor extension** (`.github/workflows/release-prep.yml`):
    after the existing "Create or update release-prep PR" step,
    add a second cycle (checkout master / run mutators with
    `--scope=master` / peter-evans to open
    `release-finalize/<rel-branch>` PR against master as a draft).
  - **Tests**: `PostReleaseTargetsMutatorTest` with fixture
    release-targets.yml inputs + expected outputs. Covers the
    three transformations + the single-rel-branch idempotency + the
    multi-row unreleased-placeholder drop case.
  - **YAML comment preservation**: line-based surgical edits (regex
    or string replace), not parse-and-dump via Symfony YAML — the
    release-targets.yml file has substantial human-authored comments
    that explain each field, and losing them would degrade
    maintainer experience. The mutations are small + structurally
    predictable (3 specific transformations), so surgical edits are
    tractable.

- **Phase B scope (historical, moot as of 2026-07-01):** Original
  plan was to cherry-pick the conductor extension to rel-810 so the
  8.1.1 release benefits. 8.1.x was abandoned before ship; rel-820
  (cut from master post-Phase-A) inherited the extension in its
  cut-time snapshot, so no rel-810 backport ever happened. Kept
  here for the workflow pattern (rel-branch worktree from
  `--base https://github.com/openemr/openemr.git#rel-810`, commit
  with `--no-verify`, YAML + PHP both required because rel-branch
  conductors invoke their own `src/Common/Command/...` tree) —
  applicable if a future patch on an older rel branch needs a
  release-machinery cherry-pick.

- **The "partner PR" pattern generalizes**. The dual-PR
  (rel-branch + master, both managed by one workflow, both drafts
  → mark Ready → merge) pattern appears in TWO contexts:
  - **Release-time** (workstream 3 / G11 / this work): conductor
    fires on rel-* push → opens release-prep PR on rel-* + opens
    release-finalize PR on master.
  - **Branch-cut** (workstream 2 / G4 + G5): cut detection fires →
    opens post-cut PRs on the new rel branch (e.g., copy translation
    file from prior rel, turn off dummy-translation global, other
    post-cut hygiene) + opens post-cut PR on master (bump version.php
    to next-dev via `VersionPhpMasterMutator`).

  The shared infrastructure (extended MutatorContext, dual-checkout
  workflow structure, peter-evans pattern) built in Phase A is
  designed to be reusable by workstream 2 without rework.

### G12 — Patch-cycle bootstrap on rel-* requires manual SQL skeleton + docker scaffolding + master file-rename  *(workstream 6 design)*

**STATUS: SHIPPED 2026-07-01** as workstream 6 / openemr/openemr#12697
(merge commit `c1af6370a0`), landed directly after workstream 2's
#12696 the same day. Delivered as scoped in a single PR: new
`openemr:patch-prep` command + `.github/workflows/patch-prep-automation.yml`
(triggering on push to `rel-*` with `paths: version.php` + resolver
gate) + 2 new mutators (`MasterSqlPatchBridgeMutator`,
`PatchPrepReleaseTargetsMutator`) + strictly-additive
`MutatorContext::$fromVersion` extension + tests. Reality matched
plan; branch-cut callers unaffected by the context extension as
designed (back-compat by construction). First production exercise
fires at the patch after 8.1.1 (rel-810's `8.1.1 → 8.1.2-dev`
transition) — contingent on the workflow YAML + supporting PHP being
cherry-picked to rel-810 alongside the workstream 3 Phase B set, else
fall back to a one-time manual patch-prep PR pair for that transition.

- **What:** When a maintainer bumps `$v_patch` in `version.php` on a
  `rel-*` branch to start a new patch dev cycle (e.g., rel-810 going
  from `8.1.0` to `8.1.1-dev` after 8.1.0 was the last shipped
  version on the branch — or 8.1.1 to 8.1.2-dev after 8.1.1 ships),
  multiple coordinated mechanical edits across rel-* + master are
  needed today that are all manual:
  - **Both sides — docker upgrade scaffolding** (per the `docker
    upgrade actions mandatory per release` rule, PRs
    #12608/#12609): bump 3 docker-version files (`docker-version`,
    `docker/release/upgrade/docker-version`,
    `sites/default/docker-version`); create
    `docker/release/upgrade/fsupgrade-(N+1).sh` stub; extend
    `docker/release/Dockerfile` to add the new fsupgrade script
    name to BOTH the `COPY upgrade/...` block AND the `RUN chmod
    500 ...` block.
  - **Rel-* side** — create a blank SQL upgrade skeleton at
    `sql/X_Y_(P-1)-to-X_Y_P_upgrade.sql` (long Comment Meta
    Language Constructs header; empty body — body fills in
    per-patch as the dev cycle progresses).
  - **Master side** — create the same blank SQL skeleton (mirror of
    the rel-side file — cross-branch propagation) AND rename
    master's existing long-lived bridge file from
    `sql/X_Y_(P-1)-to-X_(Y+1)_0_upgrade.sql` to
    `sql/X_Y_P-to-X_(Y+1)_0_upgrade.sql`, preserving the bridge
    file contents byte-for-byte (the bridge accumulates in-flight
    dev-cycle SQL across patches; only the "from" anchor in the
    filename advances).
  - **Master side** — `.github/release-targets.yml` updates: add
    the new dev row for the target rel branch (`docker_tags:
    <target-version>,next`), drop any prior placeholder rows for
    that same rel branch (rows flagged `unreleased: true` per the
    multi-row mechanism added in openemr/openemr#12656).

  Today: P8 in the canonical 8.1.1 release sequence captures this
  manual work for the cut-time-only scope; the broader patch-cycle
  bootstrap case (any rel branch, any patch, between ships) was
  unstructured until this gap was identified.

- **Design (2026-06-30):** New workflow
  `.github/workflows/patch-prep-automation.yml` triggered on push
  to `branches: rel-*` matching `paths: version.php`, with a
  resolver step that gates on:
  1. Skip cleanly on branch-creation events (`before` SHA all zeros)
     — workstream 2 (branch-cut) owns that lifecycle event.
  2. Fetch before-state + after-state `version.php` via GitHub API
     (`github.event.before` vs `github.event.after`); parse
     `$v_major`, `$v_minor`, `$v_patch`, `$v_tag` via regex.
  3. **Gate**: `$v_patch` must have strictly increased.
  4. **Gate**: after-state `$v_tag` must be `-dev` (excludes
     release-prep's mid-flight `-dev` strip events that also bump
     `$v_patch` in some flows).
  5. **Gate**: same major + same minor before/after.

  Two coordinated **ready-for-review** PRs (not drafts, mirroring
  workstream 2's branch-cut PRs — patch-prep PRs should land fast):
  - **Rel-side**: `patch-prep/<rel-branch>` → base `<rel-branch>`,
    carrying docker upgrade scaffolding + new SQL upgrade skeleton.
  - **Master-side**: `patch-prep/<rel-branch>-master` → base
    `master`, carrying same docker upgrade scaffolding + same new
    SQL skeleton (mirror) + master bridge-file rename + release-
    targets row insert + placeholder drop.

  **Mutator reuse + extension:**
  - `DockerUpgradeScaffoldMutator` (NEW in workstream 2 / PR
    #12696) — reused as-is, both sides.
  - `SqlUpgradeSkeletonMutator` (existing) — reused with extension:
    new `MutatorContext::$fromVersion` field (optional,
    `MAJOR.MINOR.PATCH`) introduced because rel-side `version.php`
    has already been bumped at workflow trigger time; the post-bump
    `$v_patch` is the *target*, not the *from*. Mutator falls
    through to existing version.php-derived behavior when
    `fromVersion` is null — branch-cut callers unaffected.
    Back-compat by construction.
  - 2 new mutators (master-side only):
    - `MasterSqlPatchBridgeMutator` — performs the bridge file
      rename; preserves body byte-for-byte. Reports both old and
      new paths in `MutatorResult::changedFiles` (rename = delete +
      create).
    - `PatchPrepReleaseTargetsMutator` — inserts new dev row +
      drops placeholders scoped to the target rel branch only
      (unlike `BranchCutReleaseTargetsMutator` which drops
      uniformly). Line-based surgical edits to preserve comments;
      Symfony YAML used as a structural sanity check on the result.

  **Command + workflow shape:** new sibling command
  `openemr:patch-prep` (NOT a `--scope=<x>` extension to
  `openemr:release-prep` — matches the precedent set by workstream
  2's `openemr:branch-cut`). Takes `--target-version`,
  `--rel-branch`, `--prev-version`, internal `--side=rel|master`
  for mutator-list selection. `workflow_dispatch` escape hatch
  takes the same inputs explicitly for manual recovery.

- **Lifecycle relationship to workstreams 2 + 3 (lifecycle
  coverage):**

  | Lifecycle event | Workstream | Trigger |
  |---|---|---|
  | Minor branch cut (`rel-NNN0` created) | 2 | `on: create:` for `rel-NNN0` refs |
  | Patch dev cycle start (`$v_patch` bump on rel branch) | **6** | `on: push:` `rel-*` w/ `paths: version.php` + resolver gate |
  | Per-release ship (rel branch merges to tag) | 3 | conductor `on: push:` `rel-*` (existing) |

  Together, workstreams 2 + 3 + 6 cover the full release-lifecycle
  automation surface. This closes G12 in tandem with G4 (workstream
  2) and G11 (workstream 3 Phase A).

- **Status:** Workstream 6 SHIPPED 2026-07-01 as PR #12697 (merge
  commit `c1af6370a0`). Implementation delivered as one PR (new
  command + 2 new mutators + `MutatorContext::$fromVersion` extension
  + new workflow + tests). The MutatorContext extension is strictly
  additive — existing branch-cut and release-prep callers unaffected.

- **Conditional sequencing — resolved 2026-07-01 (revised):** 8.1.x is
  being skipped entirely — no 8.1.1 ship. rel-820 is the first rel
  branch that ships anything after the automation landed. First
  fully-automated patch-prep firing is rel-820's
  `8.2.0 → 8.2.1-dev` transition. No cherry-pick to rel-810 needed
  since rel-810 will never ship anything.

### G13 — `derive-prev-release` returned skipped-version tags  *(discovered + closed 2026-07-05)*

**STATUS: SHIPPED 2026-07-05** as openemr/openemr#12769 (master) +
#12770 (rel-820 backport, identical patch-id), with follow-up #12771
(master) + #12772 (rel-820 backport) fixing a secondary bug the initial
version missed. All four merges landed same session; full chain verified
end-to-end via a manual `workflow_dispatch` on `release-prep.yml`
producing `prev_release: 8.0.0` in the dispatch payload for target 8.2.0.

- **What:** `tools/release/bin/derive-prev-release.php` (called from
  `release-prep.yml`'s Dispatch step to populate the
  `openemr-rel-cut` / `openemr-rel-update` payload's `prev_release`
  field) walked annotated `v<M>_<m>_<p>` tags and returned the highest
  below the target. That worked as long as every tag corresponded to a
  shipped release. But **8.1.0 was cut (`v8_1_0` exists as an annotated
  tag with GitHub Release assets) and then skipped** — never publicly
  released, permanently absent from
  `website-openemr/data/releases.json`. So 8.2.0's dispatch payload got
  `prev_release=8.1.0`, and its acknowledgements + release-notes
  generated against a ~30-day window (v8_1_0..HEAD) instead of the
  correct ~5-month window (v8_0_0..HEAD). Users going 8.0.0 → 8.2.0
  would have seen a truncated changelog.

- **Fix:** `BranchVersionResolver` consults
  `website-openemr/data/releases.json` at derive time and treats any
  tag whose version isn't in the FINAL entries as skipped. Fetched
  fresh over HTTPS (`raw.githubusercontent.com`) with explicit
  timeout/max_duration. Any fetch/parse failure falls back to the
  pre-manifest annotated-tag walk (safety net so a raw-content hiccup
  can't block dispatch). Landed with constructor-injected
  `HttpClientInterface` (nullable, defaults to null → skip
  manifest lookup) so existing single-arg constructor calls in tests
  stay valid; production consumer creates `HttpClient::create()` and
  passes it in.

- **Secondary bug (openemr/openemr#12771/#12772):** the initial fix
  still walked annotated tags only, then filtered via the manifest.
  Historic SourceForge-era tags like `v8_0_0` are LIGHTWEIGHT, not
  annotated — dropped silently by the walk. So for target 8.2.0 the
  walk saw only `v8_1_0` (annotated + skipped), filtered it out via
  the manifest, fell through to `null`, and `previousRelease()`
  synthesised prev-minor as fallback → returned "8.1.0" anyway
  (target's minor is 2, prev-minor is 1, so `8.1.0`). Follow-up
  changed the flow: when manifest is available, iterate shipped-version
  list directly instead of git-tag walk. Tag walk stays as fallback
  when manifest fetch fails.

- **Not used as signal:** `unreleased: true` in
  `release-targets.yml`. That flag is transient — clears once the
  next release supersedes the placeholder row — so any code keyed
  on it would silently break in a later release cycle. The website
  manifest is durable: skipped versions are permanently absent from
  it.

- **Coordination:** `tools/release/` is not in the byte-identical set,
  so no auto-sync. Fix landed on master + rel-820 in parallel (patch-id
  parity verified: `55fa587bf66e...` on both initial fixes,
  `4aa74098c...` on both follow-ups, `c232842e11...` on both squash
  merges). rel-800, rel-704, rel-810 don't need the fix — rel-810
  isn't shipping; rel-800/rel-704 next patches don't cross the
  skipped-8.1.0 boundary.

- **Verification (2026-07-05):** After all four PRs landed and a
  `workflow_dispatch` on `release-prep.yml` fired against rel-820, PR
  openemr/website-openemr#164 regenerated with `prev_release: 8.0.0`
  in the dispatch payload — 930 PRs in the release-notes window
  (v8_0_0..HEAD, matching 1508 total commits in that range less #173's
  bot-filter drops).

### G14 — `release-docs/<version>` branches accumulated divergent history  *(discovered + closed 2026-07-05)*

**STATUS: SHIPPED 2026-07-05** as three cascading PRs on
openemr/website-openemr — #174 (initial reset-manifest-from-master, later
subsumed), #175 (rebase-per-dispatch structural fix), and #176 (restore
branch-ref fetch so `--force-with-lease` has a baseline).

- **What:** Byproduct of validating G13's fix. Even after
  `derive-prev-release` correctly returned 8.0.0, PR
  openemr/website-openemr#164 stayed CONFLICTING because the docs
  branch had been committing on top of the previous branch state on
  each dispatch. Two forms of drift compounded:
  - **File-content drift** — master's edits to unrelated
    `data/releases.json` entries (e.g. #167's 8.0.0 checksums URL
    fix) never propagated to the docs branch because
    `update-manifest.php` reads the branch's stale snapshot and only
    mutates the dispatched version's entry.
  - **History drift** — each dispatch's commit and each master merge
    to `data/releases.json` edited overlapping lines, and 3-way merge
    with master flagged spurious content-agrees-history-diverges
    conflicts even when the file content on both sides was
    identical.

- **Fix:** Rebuilt `workflow:prepare-publish` to unconditionally
  `checkout -B $BRANCH origin/HEAD` — every dispatch produces a
  single-commit branch rooted at master's current tip. Merge base
  with master is always master's tip → 3-way merge is trivial. Loses
  per-dispatch commit history on the docs branches, which nobody
  consumes (each commit was a full-file rewrite anyway).

- **Intermediate PRs the fix went through:** #174 added a
  `git checkout origin/HEAD -- data/releases.json` reset step that
  fixed content drift but not history drift (branches still
  committed on top of previous state). #175 restructured to
  `checkout -B $BRANCH origin/HEAD` — but dropping the remote branch
  fetch broke `commit-push`'s `--force-with-lease` baseline lookup,
  fell to plain push, and hit `[rejected] (fetch first)` because the
  remote branch existed. #176 restored the fetch alongside the
  master-based checkout and tightened error handling (only "couldn't
  find remote ref" is silently ignored; real fetch failures now
  surface in CI logs).

- **Verification (2026-07-05):** After all three PRs landed and a
  fresh dispatch fired, PR #164 became `mergeable: MERGEABLE` with
  `ahead: 1, behind: 0` — clean single-commit branch on top of
  current master. `data/releases.json` diff is a single-hunk add
  (the 8.2.0 DRAFT entry). No 8.0.0 formatting or content drift.

### G15 — Drift-management strategy for migrated release-machinery on rel-* branches  *(workstream 7 entry decision)*

- **What:** The workstream 7 migration brings `build-release.yml` +
  `build-release-on-tag.yml` + `build-patch.yml` + `ship-release.yml` +
  `release-announcements.yml` + their supporting PHP classes (`PackageAssembler`,
  `ChangelogGenerator`, `PreflightChecker`, `CompatibilityDeriver`,
  `ShipReleaseOrchestrator`, `AnnouncementRenderer`, `PullRequest*`, etc.)
  into `openemr/openemr`. Some of these workflows need to exist on each
  rel-* branch to fire from that branch's context (build-release-on-tag
  in particular fires on `push: tags: ['v*']` which is inherently
  branch-scoped). This creates a drift surface: rel-820's copy of the
  release-machinery can silently diverge from master's, and a bug fixed
  on master doesn't reach the branch until backport.

- **Empirical precedent:** G7 (`BranchVersionResolver` drift on rel-810,
  2026-06-23) is the reference incident — rel-810 carried a stale copy
  of a class that had been fixed on master weeks earlier; the drift
  wasn't discovered until 8.1.1 prep tried to use it. Cost: hours of
  troubleshooting during a live release-prep exercise + a surgical
  backport PR (openemr/openemr#12611). Currently only rel-810 is in
  scope (rel-800 and rel-704 rotate out without future releases per
  maintainer 2026-06-23), but every future rel-* branch inherits the
  same drift risk unless a mechanism prevents it.

- **Comparison with the docker pipeline:** The docker-pipeline migration
  (completed 2026-06-20) explicitly instituted a byte-identical
  enforcement mechanism because docker workflows fire from each rel-*
  branch's tree and drift there was previously a live headache. That
  mechanism has three moving parts, all working in production
  (validated during Track A #12778 landing on 2026-07-06):
  - **Source of truth:** `.github/docker-byte-identical.yml` FILES_ALL
    list
  - **Canary:** `docker-validate-byte-identical.yml` fails PRs when
    any FILES_ALL file drifts across branches
  - **Auto-sync:** `sync-byte-identical.yml` opens sync PRs on master
    push to backfill each rel-* branch

- **Three options for release-machinery drift management:**
  1. **Per-branch copies, ad-hoc backport** (status quo pre-G7).
     Every workflow + supporting class lands on every rel branch;
     bugs get backported when discovered. Cost: G7-class drift bugs
     surface at release time.
  2. **Per-branch copies + byte-identical canary + auto-sync**
     (docker-pipeline pattern extended). Add the migrated files to
     FILES_ALL; the canary catches drift; auto-sync backfills.
     Adds ~5-10 files per phase to the byte-identical surface. Same
     mechanism that already works in production for docker.
  3. **Reusable workflows** (caller/impl split). Master owns the
     real workflow implementations; rel branches carry thin caller
     stubs invoking master's impl via
     `uses: openemr/openemr/.github/workflows/*-impl.yml@master`.
     Supporting PHP classes live on master only; the impl workflow
     checks out master's `tools/release/` tree explicitly regardless
     of which branch fired the caller. Drift impossible by
     construction. Structural refactor per workflow; higher upfront
     cost.

- **Migration doc coverage:** The tradeoff table + revisit criteria
  live in the migration doc's `## Pre-Phase-1 architectural decision:
  per-branch copies vs reusable workflows` section (currently deferred
  to workstream 7 entry). This gap formalizes the same question as a
  tracked item so it doesn't get lost in the migration doc's phasing
  discussion.

- **Status:** **Locked 2026-07-07 — Option 2 (byte-identical canary +
  auto-sync).** Reasons in weight order:
  1. Production-validated this session. Track A openemr/openemr#12778
     landed on master → sync-byte-identical fired → produced
     #12787/#12788/#12789 auto-sync PRs against rel-820/800/704 within
     13 minutes. Zero manual per-branch work. Real evidence, not theory.
  2. Lower migration risk. Option 3 (reusable workflows) is a
     structural refactor per workflow — adds complexity to the
     migration itself. Option 2 is "add files to FILES_ALL" — trivial.
  3. Same team mental model. Byte-identical is already understood
     from the docker pipeline; extending it is a small delta. Option 3
     introduces caller/impl decomposition + `uses: @master` cross-branch
     action refs — a new pattern nobody in this codebase has used.
  4. Doesn't preclude option 3 later. Migration doc explicitly notes
     option 3 is an optimization on top of option 2 that can land later
     without redoing migrated work. Zero lock-in.
  5. Sync PRs are review-gated by default (auto-merge intentionally
     off — from sync-byte-identical.yml's header). Drift-prevention
     without giving up substantive review.
  6. Preserves customization escape hatch. If a specific rel-* ever
     needs legitimately divergent build behavior, remove the file from
     FILES_ALL (or move it to the opt-out comment block) — the sync
     PR reviewer sees the drift and decides case-by-case. Option 3
     is much more restrictive (would require forking the impl or
     pinning caller to a SHA, both brittle).

- **File-set sizing:** Only Phase 2 (build-release + build-release-on-tag
  + build-patch) fires from rel-* branches, so only Phase 2 adds to
  FILES_ALL. Phases 3-6 are master-only (ship-release orchestrator,
  announcements, contract flip, deletions) — no drift surface.

  | Phase | Workflows | PHP src | Bin scripts | Adds to FILES_ALL |
  |---|---|---|---|---|
  | Phase 2 | 3 | ~10-12 | ~6-8 | **~20-25 files** |
  | Phase 3 | 0 | 0 | 0 | 0 (master-only) |
  | Phase 4 | 0 | 0 | 0 | 0 (master-only) |
  | Phase 5 | 0 | 0 | 0 | 0 (master-only) |
  | Phase 6 | 0 | 0 | 0 | 0 (deletions) |

  Current docker FILES_ALL is 8 files. Post-migration total: ~30 files.

- **Recommended shape: enumerate workflows individually, use a glob
  for the PHP tree.** Since `tools/release/` is one composer project,
  splitting per-class between "on rel-*" and "master-only" is
  awkward — cleaner to include the whole tree via a glob pattern:
  ```yaml
  files:
    - .github/workflows/build-release.yml
    - .github/workflows/build-release-on-tag.yml
    - .github/workflows/build-patch.yml
    - tools/release/**            # whole tree byte-identical
  ```
  Cost: some ship-release / announcement PHP classes end up as dead
  code on rel-* branches (their workflows never fire from rel-*, so
  the code sits unused). ~10-15 KB dead weight per rel-* branch —
  trivial. Benefit: no per-file curation as classes get added or
  removed during Phase 2/3/4 development. Sync-byte-identical.yml's
  script needs to be verified against glob expansion at phase kickoff
  (should work per its FILES_ALL iteration pattern, but worth explicit
  test).

- **Related gaps:** G7 (empirical driver), G10 (future consideration
  of retiring the docker-pipeline canary in favor of reusable workflows
  — that path was closed by locking option 2 here; G10 stays open as
  a separate future consideration if reusable-workflows appetite ever
  materializes).

### G16 — Conductor overshoots to next patch version post-tag  *(discovered live 2026-07-08, SHIPPED 2026-07-10)*

**STATUS: SHIPPED 2026-07-10** as openemr/openemr#12868 (master)
+ #12872 (rel-820 backport, patch-id parity verified via
`c25529e29e5459dac9e3be5b5a4d4f39bd921e7b`). Also required
#12871 as a preceding rel-820 doc catch-up to make #12872 a
clean cherry-pick.

Fix approach: state gate in `release-prep.yml`'s Resolve step
that parses version.php via a shell `parse_version_php` helper
(mirroring `patch-prep-automation.yml`'s existing pattern) and
requires `$v_tag == '-dev'` before proceeding. When absent, the
step sets `should-run=false` and 9 subsequent steps in the
`prep` job skip cleanly via a `steps.resolve.outputs.should-run
!= 'false'` `if:` condition. Target version derived directly
from version.php's own `MAJOR.MINOR.PATCH` — the maintainer's
explicit choice when bumping the branch into dev — rather than
`highest_patch + 1` from the tag walk. Includes belt-and-braces
error paths for parser drift + branch/version.php major-minor
consistency (both from CodeRabbit review). No changes to
`BranchVersionResolver::branchToVersion()` itself; the tag walk
is still used from the finalize job where its semantics are
correct.


- **What:** After a release tag is created, the release-prep conductor
  auto-advances rotation as if the next patch cycle has already
  started. On the 8.2.0 ship it produced four artifacts pointing at a
  nonexistent `v8_2_1`:
  - **openemr/openemr#12767** (finalize-on-master PR): rel-820 row's
    `openemr_version_ref` force-pushed from `rel-820` to `v8_2_1`.
    The `docker-validate-release-targets.yml` guard blocked the merge
    with `openemr_version_ref 'v8_2_1' does not resolve` (HTTP 404 on
    raw.githubusercontent.com fetch).
  - **openemr/openemr#12843** (release-prep 8.2.1 PR): new bot PR
    bumping `version.php` + `docker/production/docker-compose.yml` +
    `swagger/openemr-api.yaml` + OpenApiDefinitions to 8.2.1.
  - **openemr/website-openemr#179** (release-docs 8.2.1 DRAFT PR):
    generated acknowledgements + release-notes for a nonexistent
    8.2.1 against a `prev_release=8.2.0` window.
  - Docker Hub `latest` fanout consequence: the guard-blocked #12767
    stopped the corrected `release-targets.yml` from reaching
    master, which delayed the `latest` tag promotion to 8.2.0 until
    the ref was corrected.

- **Policy:** rel-`NNN0` stays pinned at the just-released tag
  (`v_X_Y_Z`) until an explicit patch cycle is started (via a
  `$v_patch` bump on the rel branch — workstream 6's patch-prep
  trigger surface). 8.2.1 is only a valid target when someone
  decides to make it one — not on 8.2.0's ship.

- **Immediate workarounds applied (2026-07-08):**
  - #12767: force-pushed a corrective one-line edit changing
    `openemr_version_ref: v8_2_1` back to `v8_2_0`; title corrected
    from "finalize 8.2.1" to "finalize 8.2.0"; merged.
  - #12843: closed as "no 8.2.1 patch cycle planned; conductor
    overshoot after 8.2.0 tag creation".
  - website #179: closed as stale draft.

- **Root cause hypothesis:** whichever post-tag hook in the
  conductor computes the next `openemr_version_ref` treats the
  just-shipped tag as if the branch has already entered
  `(patch+1)-dev`. Should either (a) point at the just-released tag
  (`v_X_Y_Z`) and hold until a patch cycle explicitly starts, OR
  (b) key the rotation on a `version.php` bump event on the rel
  branch (mirroring workstream 6's patch-prep automation trigger
  surface), not on the tag creation.

- **Fix scope:** single conductor code fix eliminates all four
  downstream symptoms.

### G17 — Redundant `push: tags: ['v*']` trigger on `docker-build-release.yml`  *(discovered 2026-07-08, SHIPPED 2026-07-10)*

**STATUS: SHIPPED 2026-07-10** as openemr/openemr#12862, bundled
with G18. Removes the `push: tags: ['v*']` trigger and drops the
now-unreachable push branches in the two resolve steps
(`resolve_docker_tags` and `resolve_openemr_version_ref`).
Byte-identical-enforced file — master merge auto-syncs to rel-820
+ rel-810 + rel-800 + rel-704 via sync-byte-identical.yml.
Companion doc update to RELEASE_PROCESS.md step 12 landed in the
same PR.


- **What:** `docker-build-release.yml` currently triggers on
  `push: tags: ['v*']` in addition to `workflow_dispatch`. The
  orchestrator already fires per-branch fanout via
  `push: paths: [.github/release-targets.yml]` on master, dispatched
  to `docker-build-release` as `workflow_dispatch`. The tag-push
  trigger is a second path to the same image content and causes
  double-builds every release.

- **8.2.0 concrete observation:** Tag-push run 28973845615
  (event=push, branch=v8_2_0) built + pushed
  `openemr/openemr:8.2.0`. After #12767 merged, orchestrator fanout
  run 28976847649 (event=workflow_dispatch, branch=rel-820) built +
  pushed the same `8.2.0` + `latest` from `release-targets.yml`
  state. Content was equivalent — no correctness issue, just
  wasted CI + two orphan image digests on Docker Hub.

- **Fix:** Remove `push: tags: ['v*']` from
  `docker-build-release.yml`. Rely on the orchestrator (release-
  targets.yml push + daily 06:00 UTC cron + manual dispatch) as
  the sole trigger surface. Loses the "immediate build on tag push"
  reflex, gains a consistent-state guarantee: every docker build
  reflects the current committed `release-targets.yml` and cannot
  race a mid-flight release-targets update.

- **Related:** G18 (concurrency group) would prevent the wasteful
  overlap without removing the tag trigger, but G17 is the cleaner
  fix — one trigger surface instead of two.

### G18 — No `concurrency:` group on `docker-build-release.yml`  *(discovered 2026-07-08, SHIPPED 2026-07-10)*

**STATUS: SHIPPED 2026-07-10** as openemr/openemr#12862, bundled
with G17. Adds `concurrency: docker-build-release-${{ github.ref
}}-${{ inputs.docker_tags }}` with `cancel-in-progress: false`.
Key includes `inputs.docker_tags` per CodeRabbit review — same
branch with different `docker_tags` (multi-row-per-branch case:
a rel-* branch with both a stable-tag row and an `unreleased:
true` next-version row) fans out in parallel because they push
different registry tag pointers with no shared race surface.
Same-branch/same-tags dispatches serialise as intended.


- **What:** `docker-build-release.yml` has no `concurrency:` block,
  so multiple simultaneous invocations against the same branch/tag
  can race. Observed a benign version of this during 8.2.0 ship
  (the same double-build called out in G17 — tag-push +
  orchestrator-fanout running concurrently, both building the same
  v8_2_0 source, pushing the same `8.2.0` tag pointer, last-write-
  wins with identical content = no functional impact).

- **Real race we haven't hit yet:** two orchestrator-fanout runs
  for the same branch (e.g., release-targets.yml push + daily cron
  tick landing close together) would push the same tag
  simultaneously → registry sees both pushes → tag pointer race +
  wasted CI + potential digest-swap flapping until the last push
  wins.

- **Historical fix sketch (superseded by the shipped key above):**
  the original proposal was
  `concurrency: docker-build-release-${{ github.event.inputs.branch
  || github.ref }}` with `cancel-in-progress: false` (regenerations
  are cheap; cancelling could lose state mid-push). CodeRabbit
  review flagged that this over-serialised the multi-row-per-branch
  case (distinct `docker_tags` on the same branch push independent
  registry pointers), so the shipped key adds `inputs.docker_tags`
  — see STATUS block above for the actual expression.

### G19 — `raw.githubusercontent.com` rate-limit + misleading error on version.php pre-fetch  *(discovered live 2026-07-08, SHIPPED 2026-07-11)*

**STATUS: SHIPPED 2026-07-11** as openemr/openemr#12883.
Applied uniformly across three version.php fetches in two
release-flow workflows:

- `.github/workflows/docker-build-release.yml` — pre-build
  IMAGE_VERSION derivation (1 call).
- `.github/workflows/docker-validate-release-targets.yml` —
  "Verify every openemr_version_ref resolves" step (1 call) +
  "Cross-check docker_tag version" step's non-master fetch (1
  call). Master row still uses the local PR checkout (chicken-
  and-egg preserved).

Two coupled changes at each site:

1. Anonymous `curl` against `raw.githubusercontent.com` → `gh api`
   at `/repos/openemr/openemr/contents/version.php?ref=$REF`.
   Content fetches use `Accept: application/vnd.github.raw` to
   get the file body directly; status-only probes use the default
   representation and check the return code. Each step gets
   `GH_TOKEN: ${{ secrets.GITHUB_TOKEN }}` in `env:`. Authenticated
   5000/hr per-token budget replaces anonymous 60/hr shared-IP.
2. Error path distinguishes HTTP 404 (real bad ref → "does not
   resolve in openemr/openemr; check release-targets.yml") from
   any other failure (429, 5xx, network — surfaces the underlying
   `gh api` error verbatim instead of the previous misleading
   "ref likely doesn't exist" message).

CodeRabbit review on the initial commit caught that
`docker-validate-release-targets.yml` had the same vulnerability;
the follow-up commit extended the fix to that file too. The
`docker-build-release.yml` fix auto-syncs to rel-820 + rel-810 +
rel-800 + rel-704 via `sync-byte-identical.yml` (byte-identical-
enforced file). `docker-validate-release-targets.yml` is master-
only (fires only on `pull_request: branches: [master]`) — no
cross-branch propagation needed.


- **What:** `docker-build-release.yml` prefetches
  `https://raw.githubusercontent.com/openemr/openemr/${REF}/version.
  php` via unauthenticated `curl` to sanity-check the
  `openemr_version_ref` before building. On the 8.2.0 orchestrator
  fanout, the rel-820 build hit HTTP 429 (rate limit) and reported
  `##[error]Couldn't fetch version.php at openemr@v8_2_0. The ref
  likely doesn't exist; check release-targets.yml.` — a misleading
  message: the tag existed; the fetch was throttled after earlier
  validate-loop fetches + all 4 fanout branches hitting the same
  URL simultaneously.

- **Discovery-time fix sketch (superseded by shipped fix — see STATUS
  block above):** originally scoped as two parts —
  1. **Retry-with-backoff on 429:** wrap the curl with 3-5 retries
     spaced by `Retry-After` before failing.
  2. **Distinguish 404 vs 429 in the error message.**

  The shipped fix picked the "or" from part 1 — swap anonymous
  `curl` for authenticated `gh api` at all three fetch sites,
  bypassing the 60/hr anonymous rate ceiling entirely — plus part 2's
  error-path split. No retry-with-backoff needed since the 5000/hr
  authenticated budget makes the throttle window essentially
  unreachable in normal operation.

- **Recovery cost during 8.2.0 ship:** ~20 min manual rerun latency
  after diagnosing the 429 was the cause. Would have been zero with
  either fix in place.

### G20 — `openemr-tag` event schema drops `prev_release` end-to-end  *(discovered 2026-07-08, refined 2026-07-09, SHIPPED 2026-07-11)*

**STATUS: SHIPPED 2026-07-11** as a coordinated three-repo change:

- openemr/openemr-devops#855 — canonical
  `tools/release/contracts/dispatch.schema.json`: `tagData`
  block adds `prev_release` to `required` + `properties`. Also
  updates the four fixture copies (dispatch/good-tag*.json and
  the two vendored self-test schemas) to carry the field and
  bump `8.1.0 → 8.2.0` (8.1.0 was a prerelease that never
  publicly shipped and read misleadingly as if it had).
- openemr/website-openemr#189 — website envelope schema +
  `inputs-to-envelope.jq`'s openemr-tag branch (was the sole
  event that omitted `prev_release`) + three fixtures updated
  to carry the field and use 8.2.0.
- openemr/openemr#12887 — vendored copy of the canonical
  schema, `release-prep.yml`'s openemr-tag emitter now derives
  `prev_release` via `derive-prev-release.php` and passes
  `--prev-release`, `DispatchDataBuilder::EVENT_TAG` match arm
  reads the CLI option into the emitted data block, tests and
  fixtures updated to match.

Together the three PRs close the schema-strips-prev_release
chain so the next FINAL cut carries the field end-to-end. The
downstream `release-docs.yml` generators (acknowledgements +
release-notes), gated on `if: prev_release != ''`, will fire
on FINAL cuts instead of silently skipping.

The 8.2.0 acknowledgements page recovery was already handled
out-of-band via openemr/website-openemr#181's manual
openemr-rel-update dispatch. This shipping is prospective.


- **What:** website-openemr's `release-docs.yml` gates two steps on
  `if: prev_release != ''` — "Generate acknowledgements" (writes
  `content/acknowledgements/$VERSION.md`) and "Generate release
  notes" (writes `content/release-notes/$VERSION.md`). On the 8.2.0
  shipping path, the `openemr-tag` dispatch fired without
  `prev_release` and both steps SKIPPED. The `openemr-rel-cut` /
  `openemr-rel-update` dispatches from earlier in the same cycle
  DID carry `prev_release` and generated the pages, but those were
  on the pre-final DRAFT content — and in the case of the 8.2.1
  overshoot (G16), on wrong-version content that got closed as
  stale. Net result: no `content/acknowledgements/8.2.0.md` or
  `content/release-notes/8.2.0.md` exists on the FINAL release
  branch.

- **Recovery attempt (2026-07-09):** manually fired
  `workflow_dispatch` on `release-docs.yml` with explicit
  `event=openemr-tag`, `prev_release=8.0.0`, and other v8_2_0
  payload fields. Run 28990379608 completed successfully — but
  both "Generate acknowledgements" and "Generate release notes"
  STILL skipped in the output. Digging in confirmed the root cause
  is DEEPER than "openemr/openemr's tag dispatch omits
  `prev_release`" — the openemr-tag event actively STRIPS
  `prev_release` at the schema/envelope layer regardless of source
  (repository_dispatch OR workflow_dispatch).

- **Three-place fix (all in openemr/website-openemr):**
  1. `tools/release-docs/contracts/dispatch.schema.json` — the
     openemr-tag event schema (lines 91-111) sets
     `additionalProperties: false` and lists only `["tag", "branch",
     "version"]` in `required` + `properties`. `prev_release` needs
     to be added to both. Compare to the rel-cut / rel-update event
     schemas (lines 49-69, 70-90) which already require it.
  2. `tools/release-docs/contracts/inputs-to-envelope.jq` (line
     20-23) — the openemr-tag branch of the if/else drops
     `prev_release` even when the workflow_dispatch input carries
     it:
     ```jq
     if   .event == "openemr-tag"
     then {tag: .tag, branch: .branch, version: .version}
     else {branch: .branch, version: .version, prev_release: .prev_release}
     end
     ```
     Needs `prev_release: .prev_release` added to the openemr-tag
     branch.
  3. openemr/openemr side — release-prep's tag-dispatch emitter
     needs to include `prev_release` in the `data` payload of the
     openemr-tag repository_dispatch. Same value as the earlier
     cut/update dispatches (via `derive-prev-release.php`, fixed
     via G13 on 2026-07-05).

  All three parts are required. Any one alone leaves the pipe
  broken: (1) without (2) doesn't affect envelope building; (2)
  without (1) fails schema validation; (3) without (1)+(2) still
  loses the value at the boundary.

- **Design refinement (2026-07-09):** The three-place fix restores
  BOTH release-notes and acknowledgements generation on the tag
  path — but only acknowledgements need to LAND on master after
  the fix. Per the "GitHub Release body is source of truth for
  release notes" design (see G22), the website's per-version
  release-notes markdown becomes a maintainer-preview artifact
  visible in the DRAFT PR during rel-cut/rel-update dispatches but
  is not merged to master on the FINAL cut. release-docs.yml will
  need a companion change: on `openemr-tag` event, either skip
  "Generate release notes" or delete `content/release-notes/
  $VERSION.md` from $STAGING before `workflow:commit-push`. See
  G22 for the full surface trim + upstream filter alignment.

- **Related:** G21 (no layout links to these pages) means even a
  fixed generation path doesn't surface acknowledgements on the
  public site until layouts are wired.

### G21 — No layout links to per-version acknowledgements or GitHub Release notes  *(discovered 2026-07-08, refined 2026-07-09, acknowledgements half CLOSED 2026-07-09, release-notes half CLOSED as won't-do 2026-07-09)*

**STATUS: acknowledgements half SHIPPED 2026-07-09** via
openemr/website-openemr#182 (`layouts/section/downloads.html` +
`layouts/section/releases.html`, both use
`site.GetPage "/acknowledgements/<version>"` for graceful
degradation).

**STATUS: release-notes / changelog half CLOSED as won't-do 2026-07-09.**
Decision (during #184 review): no dedicated changelog surface on
the public site. GitHub Release body + downloadable `changelog.md`
release asset are the source of truth for release notes; the
existing "Release notes (GitHub)" link on both layouts already
takes users there. Website's release-docs DRAFT PR keeps
generating a per-version release-notes markdown for maintainer
preview during development, but the file is not surfaced on the
public master. G22 (align GitHub Release body + codebase
`CHANGELOG.md` filter algorithms to drop bot commits) remains
the follow-up so the two surfaces stay high-quality without
depending on the website's `gen-release-notes.php` for filtering.


- **What:** website-openemr's release-docs workflow generates per-
  version acknowledgements markdown at
  `content/acknowledgements/$VERSION.md`. When present, Hugo renders
  it at `/acknowledgements/$VERSION/` per the section-page
  convention. But no layout template on the site links to it.
  `grep` of `layouts/section/{downloads,releases}.html` +
  `layouts/shortcodes/release-status.html` for "acknowledg" or
  "release-notes" returns nothing.

- **Impact:** Even when the generation path fires (which — per G20
  — it currently doesn't for FINAL cuts), the content is
  inaccessible to users except by typing the URL directly.

- **Fix (per 2026-07-09 design refinement, see G22):** Add
  per-version link entries to `layouts/section/releases.html`
  and/or `layouts/section/downloads.html`. Two link targets per
  released version:
  - **Release notes:** point at the GitHub Release URL, computed
    from the version key —
    `https://github.com/openemr/openemr/releases/tag/v${major}_${minor}_${patch}`.
    (The website does NOT surface its own per-version release-
    notes markdown on master — that's a DRAFT-PR-only artifact.
    See G22.)
  - **Acknowledgements:** point at Hugo's rendered page for the
    per-version markdown, via
    `.Site.GetPage "/acknowledgements/$version"` — omit the link
    when the page doesn't exist (graceful degradation for pre-
    mechanism releases without generated pages).

- **Related:** G20 needs to land first (or in parallel) for the
  acknowledgements pages to exist for 8.2.0+. G22 defines the
  "GitHub Release body = source of truth for release notes"
  design that shapes the release-notes link target choice.

### G22 — GitHub Release body + repo CHANGELOG.md need the website's dependabot filter algorithm  *(discovered 2026-07-09, fix in flight 2026-07-12, PRs 4+5+8 landed 2026-07-13, PRs 6+7+10 landed 2026-07-14, PR 9 landed 2026-07-15 → **CLOSED**)*

**Status: CLOSED — 10 of 10 PRs SHIPPED** plus 6 post-slice follow-ups shipping the release-amendment workflow (see below). Ten-PR "Changelog surface early-migration slice" (see `docs/release-mechanism-migration-from-devops.md` for the plan). Slice consolidated the changelog content across all three surfaces (website release-notes / codebase CHANGELOG.md / GitHub Release body) into a single generator that lives in openemr/openemr, ported the website filter along the way, and retired the website generator + the two post-tag changelog PRs. As of 2026-07-15:

- **PR 1** openemr/openemr#12896 — rename `docker-byte-identical.yml` → `byte-identical.yml` (SHIPPED)
- **PR 2** openemr/openemr#12904 — glob-pattern support in validator + sync scripts (SHIPPED)
- **PR 3** openemr/openemr#12910 — add release-mechanism surface to byte-identical.yml (SHIPPED)
- **Pre-PR-4 refactor** openemr/openemr#12924 — extract manifest parsing into shared `list-manifest-paths.sh` + BATS coverage (SHIPPED). Not in the original slice plan; added after two consecutive workflow yq bugs traced back to three-way parsing duplication.
- **PR 4** openemr/openemr#12925 + openemr/openemr-devops#857 — move ChangelogGenerator + friends to openemr, wire ChangelogMutator, retire devops's `changelog-pr.php` (SHIPPED same-day coordinated to avoid the "release cut in the gap" window where devops has stopped opening the two post-tag PRs but the mutator isn't in place yet)
- **PR 8** openemr/openemr#12928 + openemr/openemr#12933 (rel-820 config-file ports for `.composer-require-checker.json` + `.codespell-ignore-words.txt`) + auto-sync openemr/openemr#12932 — CompatibilityMutator wired after ChangelogMutator on both scopes; `CompatibilityNotesRenderer::inject()` idempotence fixed (with a CR-round-1 catch scoping the strip to the first `## ` section so older releases' compat blocks are preserved); latent ChangelogMutator relBranch bug from PR 4 fixed (workflow now passes `--rel-branch` on rel scope). Resequenced 2026-07-13 to land BEFORE PR 5 (compat-gap window: PR 5's section-extract would have pulled entries missing the compat block for 8.2.1+ without the mutator in place). (SHIPPED)
- **PR 5** openemr/openemr-devops#858 — rewire devops `build-release.yml` to section-extract from openemr's tagged CHANGELOG.md; deleted ChangelogGenerator + CompatibilityDeriver + CompatibilityNotesRenderer + their bin wrappers from devops; new `extract-changelog-section.php` reads the pre-computed section (both filtered PR list + Minimum-supported-versions block, both baked into openemr's CHANGELOG.md by PR 4 + PR 8 mutators); also cleaned up dead `base_ref` end-to-end. (SHIPPED)
- **PR 6** openemr/website-openemr#190 — retired website's `gen-release-notes.php` + `ReleaseNotesGenerator.php` + test + Taskfile task; workflow "Generate release notes" step replaced with scrub-stale-page step (matches the retired install/upgrade-pages pattern); 8.2.0's live page at openemr.org/release-notes/8.2.0/ grandfathered (scrub only touches the current dispatch's version). AcknowledgementsGenerator untouched. (SHIPPED)
- **PR 7** openemr/openemr#12964 — retired `src/Common/Command/CreateReleaseChangelogCommand.php` (Stephen Nielson's 374-line Guzzle-based milestone helper); also removed the byte-identical manifest entry + pruned 66 stale phpstan-baseline entries across 17 files + lowered two fatal-baseline-caps (`method.notFound` 138→137, `variable.undefined` 509→508) in the same commit. 706 deletions net. Unblocks PR 10. (SHIPPED)
- **PR 9** openemr/openemr#12969 (rel-820 sync openemr/openemr#12995 as workaround for whitespace-check failure on auto-sync openemr/openemr#12992) — fixture-based regression regenerating 8.2.0's real CHANGELOG entry from frozen inputs. Captured live gh API state via new `tools/release/bin/capture-changelog-fixture.php` one-shot (653 SHAs, 647 unique PRs). Twin-scenario fixture layout: `release-time/` (empty advisories) + `post-ghsa/` (matching advisories only). Also introduced a matcher change: `ChangelogGenerator::advisoryMatchesRange()` now matches on `vulnerabilities[].patched_versions == targetVersion` as primary signal (openemr GHSAs don't populate References with commit/PR URLs, so pre-existing reference-based matcher never fired in production). Added defensive `state === 'published'` post-filter. 3 new unit tests including a mutator idempotence test covering release-time → post-ghsa → post-ghsa → release-time round-trip. (SHIPPED)
- **PR 10** openemr/openemr#12976 (rel-820 sync openemr/openemr#12977 — docs/ not on byte-identical manifest, so manual) — RELEASE_PROCESS.md rewrite for mutator-driven flow. Deleted "Changelog PRs" subsection entirely, collapsed merge-order from 4 → 3 PRs, rewrote runbook step 6 as "edit CHANGELOG.md on release-prep PR" with hand-edit caveat, rewrote step 10 (build-release-on-tag) for section-extract flow, docs-first recovery updated. (SHIPPED)

**Post-slice follow-ups (all landed or in-flight 2026-07-15):** the slice closed the *migration* but surfaced a timing gap: GHSAs typically get published *after* the release ships, so the shipped CHANGELOG + Release body miss late-published Security sections. Not a regression from the migration (devops's `changelog-pr.php` had the same window) but the migration made it a *fixable* gap. Follow-ups:

- **openemr/openemr#12993** — docs the "when publishing a GHSA, set Patched versions to the exact release string" convention. Strict-string-equal is what PR 9's matcher checks. (SHIPPED)
- **openemr/openemr#12996** — new `.github/workflows/release-amendment.yml`. Manual `workflow_dispatch` the release manager runs post-GHSA-publish. Reuses `openemr:release-prep --scope=rel|master` on post-tag checkouts: all mutators except ChangelogMutator + CompatibilityMutator are idempotent no-op against shipped state, so the diff is scoped to CHANGELOG.md's target section. Opens `release-amendment/<version>-<rel_branch>` + `release-amendment/<version>-master` PRs via peter-evans + re-extracts + `gh release edit`s the GitHub Release body + syncs `changelog.md` attachment in one run. Preserves original release date via extract-and-restore. Validates annotated tag exists before amending. (SHIPPED)
- **openemr/openemr#12998** — rel-820 doc sync for #12993/#12996. (SHIPPED)
- **openemr/openemr#12999** — GH_TOKEN fix on amendment workflow's mutator steps. First real dry-run failed because `ChangelogMutator` shells out to `gh api` and needs `GH_TOKEN`; my workflow set `persist-credentials: false` for hardening so `gh` had no ambient token to fall back on. Fix: explicit `GH_TOKEN: ${{ steps.app-token.outputs.token }}` in mutator step env blocks. release-prep.yml has the same latent issue but happens to work today because it uses default `persist-credentials: true`; noted as separate hardening follow-up. (SHIPPED)
- **openemr/openemr#13000** — new `.github/workflows/release-mechanism-smoketest.yml`. CI-gated smoke test that runs `openemr:release-prep --scope=rel` end-to-end against rel-820 on every PR touching a release-mechanism workflow YAML or PHP file. Deliberately uses the strictest workflow shape (`persist-credentials: false` + explicit `GH_TOKEN`) so any regression in either release-prep.yml or release-amendment.yml's auth/env plumbing fails CI before merge. The `ChangelogMutatorTest` + `ChangelogGeneratorFixtureTest` unit tests don't exercise the actual `gh api` shellout (they inject FakeGitHubApi), so the smoke test is the only CI gate that catches env-plumbing bugs like #12999. (SHIPPED)
- **openemr/openemr#13004** — extract-order fix. First real dispatch surfaced a `peter-evans/create-pull-request@v8` gotcha: it resets the calling checkout's working tree back to base-branch HEAD after committing to the amendment branch. The Extract step (which pipes to `gh release edit --notes-file`) was running AFTER peter-evans, so it saw the pre-amendment content and Release body + attachment got overwritten with byte-identical pre-amendment content. Fix: reorder Extract to run BEFORE peter-evans; extracted content lives in `$RUNNER_TEMP/section.md` which survives peter-evans's reset. Saved as memory (`feedback_peter_evans_resets_working_tree.md`) for future workflows. (SHIPPED)
- **openemr/openemr#13005** + rel-820 sync **openemr/openemr#13006** — noise-filter relaxation. Review of the amendment diff showed the ported website filter was too aggressive for the CHANGELOG surface: dropped rel-branch backports (like openemr/openemr#12827 + #12832) and human-authored `fix(release):` PRs (~10 in the 8.2.0 range). Both filter rules removed. Docker auto-bump noise (the actual thing the release-scope rule was aimed at) is already handled by `isDockerBump()` + `isNoOpVersionBump()` under the DEPENDABOT branch — those stay. Also tightened chore-release-cut regex per CR round 1: requires `\s+v?\d` after "release" so `chore(docs): release notes update` no longer false-matches. Website release-notes page still uses stricter filter (different audience). (SHIPPED)
- **openemr/openemr#13007** — rel-checkout submodule leak fix. Second real dispatch (post-#13004 + #13005 + #13006) landed the amended Release body correctly, but master-side amendment PR #13003 accumulated a spurious `rel-checkout: Subproject commit <sha>` entry — master's peter-evans's `git add -A` at the workflow root treated the rel-820 checkout subdirectory (which has its own `.git/`) as a git submodule. Fix: `rm -rf rel-checkout` between the rel-side peter-evans call and the master-scope block. (SHIPPED)
- **openemr/openemr#13002 + #13003** — real amendment PRs (8.2.0-rel-820 + 8.2.0-master). Landed with the amended CHANGELOG diff (Security Fixes section with `GHSA-vv5j-6gjw-ffx9` + full PR list including the ~12 previously-filtered PRs from #13005, compare link updated to `v8_1_0...v8_2_0`, date preserved as 2026-07-08). Force-updated three times across the fix iterations before landing clean. (SHIPPED)

**End-to-end validation history for the amendment workflow:**

- Dry-run #1 (openemr/openemr actions run 29392343714, 2026-07-15 05:46Z): **failed** at mutator step, missing GH_TOKEN — prompted #12999.
- Dry-run #2 (run 29396553059, 07:11Z, post-#12999): **succeeded** end-to-end. All 28 steps green, dry-run paths correctly skipped, mutator diff previewed in step summary, `changed=true` on both scopes (GHSA-vv5j-6gjw-ffx9 matched).
- Real dispatch #1 (run 29397657588, 07:31Z, post-#12999 but pre-#13004): all steps green, #13002 + #13003 opened with correct commit content, but Release body edit put byte-identical pre-amendment content because of the peter-evans reset. Prompted #13004.
- Real dispatch #2 (run 29404476642, 09:26Z, post-#13004 + #13005 + #13006): Release body + `changelog.md` attachment correctly updated with amended content; #13002/#13003 force-updated with the fuller PR list. BUT #13003 accumulated a spurious `rel-checkout` submodule entry. Prompted #13007.
- Real dispatch #3 (run 29422237030, 14:08Z, post-#13007): **fully green end-to-end**. #13002 + #13003 show only `CHANGELOG.md` (+6/-265 each). Release body + attachment byte-identical (already amended in dispatch #2). #13002 + #13003 merged shortly after — all four surfaces (rel-branch CHANGELOG, master CHANGELOG, GitHub Release body, `changelog.md` attachment) now carry the amended 8.2.0 Security section + full PR list.

Ancillary follow-ups landed alongside: openemr/openemr#12901/#12902/#12903 (rel-branch orphan cleanup after PR 1's rename), openemr/openemr#12905 (rel-820 stale-refs cleanup), openemr/openemr#12906 (hotfix for sync workflow's RUNNER_TEMP extraction after PR 2 added a script dependency), openemr/openemr#12907/#12908/#12909 (sync PRs propagating PR 2's shared lib to rel branches), openemr/openemr#12915 (pivot PR 3's 12 release-mechanism entries from bare-string form to object form with per-entry `exclude-branches:` — rel-800/rel-704 couldn't carry the 60 release-mechanism PHP files without autoload topology, phpstan + isolated-tests + composer-require-checker were failing on the sync PRs), openemr/openemr#12916 + openemr/openemr#12920 (two consecutive workflow yq bugs surfaced during the object-form validation — object entries dumped as raw YAML splat, then paths extracted but not filtered by branch), openemr/openemr#12921/#12922/#12923 (sync PRs propagating PR 3's release-mechanism surface + object-form manifest to rel branches), openemr/openemr#12926 (auto-sync PR propagating PR 4's mutator + generator + tests to rel-820), openemr/openemr#12927 (manual rel-820 port of the ChangelogMutator whitelist entry to `.composer-require-checker.json` — that file isn't in the byte-identical set, so the sync PR didn't carry the entry and require-checker was failing on rel-820 until the manual port). Also openemr/openemr-devops#856 (bump kubernetes deployment image pin from 8.1.0 → 8.2.0 — unrelated to this slice but done in the same window).

The two follow-ups deferred from PR 4 are now first-class in the slice plan as PR 8 (CompatibilityMutator + `CompatibilityNotesRenderer::inject()` idempotence fix) and PR 9 (fixture regression against 8.2.0's real inputs) — see the PR list above.

The design + fix-scope discussion below reflects the plan the slice implements.

- **What:** website-openemr's `gen-release-notes.php` implements
  a curated dependabot filter (#173, landed 2026-07-05): keeps
  composer/npm dependabot bumps per #136 intent, drops docker-
  image bumps identified by openemr/openemr's dependabot.yml
  groups + path patterns (specifically the `openemr-images` group
  bumps like `bump openemr/openemr from flex-3.17 to flex-3.17 in
  /docker/development-insane in the openemr-images group across
  1 directory`). The result is a clean, human-readable release-
  notes markdown file.

  Two other surfaces publish "release notes" for the same version
  but do NOT apply this filter:
  - **GitHub Release body** on the `v_M_m_p` tag object (visible
    at `https://github.com/openemr/openemr/releases/tag/v_M_m_p`).
    Auto-generated at tag creation.
  - **`CHANGELOG.md`** in the openemr/openemr codebase (added per
    release via the changelog-add PRs — for 8.2.0, that was
    #12844 on rel-820 + #12845 on master). Same underlying
    changelog is uploaded as the `changelog.md` release asset on
    the GitHub Release.

  Concrete measure for 8.2.0's GitHub Release body: **794 total
  lines, ~224 (~28%) match `dependabot`/`[bot]`/`bump` patterns.**
  Long consecutive runs of the `openemr-images group across 1
  directory` bumps — precisely what #173 filters — are present
  verbatim.

- **Design (2026-07-09):** GitHub Release body is the source of
  truth for release notes on the FINAL cut. The repo
  `CHANGELOG.md` should carry the same filtered content (single
  algorithm across both). The website's per-version release-notes
  page is redundant with those two and should not land on master
  after the FINAL tag dispatch. It remains valuable as a maintainer
  preview during rel-cut/rel-update DRAFT PR cycles.

- **Fix scope (three interlocking pieces):**
  1. **Extract the #173 filter into a shared algorithm** — port
     the logic out of website-openemr's `gen-release-notes.php`
     into a form consumable by openemr/openemr's release tooling.
     Either an inline copy (byte-identical risk on drift) or a
     packaged tool that both consumers call.
  2. **Apply the filter to `CHANGELOG.md` generation** on
     openemr/openemr. Determine where the current CHANGELOG.md
     entries get produced (release-prep conductor or a
     conventional-commits tool wrapper) and inject the filter
     there. Rebuild-safe — regenerate a filtered CHANGELOG.md at
     release time from the same PR-list source.
  3. **Apply the filter to GitHub Release body generation** on
     openemr/openemr. If body is currently produced by
     release-please, configure its skip labels/paths. If custom,
     add the filter to that path. The `changelog.md` release
     asset should also be regenerated with the filter (same
     source content).

  Companion workflow change on website-openemr side (also
  described under G20's design refinement):
  - `release-docs.yml`: on `openemr-tag` event, skip "Generate
    release notes" or delete
    `$STAGING/content/release-notes/$VERSION.md` before
    `workflow:commit-push`. Preserves the release-notes preview
    in DRAFT PRs (rel-cut/rel-update dispatches) without landing
    the file on master.

- **Sequencing:** G22 needs to land BEFORE dropping website
  release-notes visibility. Until then, the website's per-version
  release-notes markdown remains the highest-quality surface
  (unfiltered GitHub Release body is not an equivalent
  replacement).

- **Related:** G20 (fix `prev_release` chain so acknowledgements
  land on the FINAL cut) is orthogonal to G22 but the design
  refinement in G20 depends on this gap's outcome. G21 (layout
  links) references G22 for the "link to GitHub Release for
  notes" target.

### G23 — `workflow:upsert-pr` misses the "merged PR + regenerated branch" case  *(discovered live 2026-07-09, SHIPPED 2026-07-11)*

**STATUS: SHIPPED 2026-07-11** as openemr/website-openemr#187.
`workflow:upsert-pr` now uses `gh pr list --head "$BRANCH" --state
open --json number` and captures the resulting PR number
explicitly. When no open PR exists it `gh pr create --draft`
regardless of whether merged/closed PRs are associated with the
branch; when one does, it `gh pr edit`s by number so no branch-
name ambiguity remains. Closes the silent-absorb failure mode
that hit the 2026-07-09 8.2.0 recovery dispatch (which required
manual `gh pr create` for #181 to salvage).


- **What:** `tools/release-docs/Taskfile.yml`'s `workflow:upsert-pr`
  task guards create-vs-edit on the presence of ANY PR for the
  branch, without filtering by state:
  ```bash
  if gh pr view "$BRANCH" --repo "$GITHUB_REPOSITORY" --json number >/dev/null 2>&1; then
      gh pr edit "$BRANCH" ...          # editing existing
  else
      gh pr create --draft ...          # opening new
  fi
  ```
  `gh pr view <branch>` returns the most recent PR for that head
  branch regardless of state. When a MERGED PR exists for
  `release-docs/<version>` and a fresh dispatch regenerates the
  branch, the task hits the edit branch and runs `gh pr edit` on
  the merged PR (a silent no-op for the actual intent — a merged
  PR can't be reopened or receive new commits). The force-pushed
  branch content sits there with no live PR pointing at it.

- **Concrete surface (2026-07-09):** Recovery dispatch for 8.2.0
  (`openemr-rel-update` event with `prev_release=8.0.0`) ran
  successfully — both `gen-acknowledgements` and
  `gen-release-notes` produced files, `workflow:commit-push`
  force-pushed `release-docs/8.2.0` to a fresh sha
  (`d31a801d4fe2`). `workflow:upsert-pr` step marked SUCCESS but
  `gh pr view release-docs/8.2.0` matched merged PR #164 →
  ran `gh pr edit #164` → workflow log shows
  `https://github.com/openemr/website-openemr/pull/164` in the
  final line. No new PR opened. Recovery manually completed by
  opening a fresh PR (#181) from the CLI.

- **Fix:** filter by state=open in the view guard:
  ```bash
  if gh pr view "$BRANCH" --repo "$GITHUB_REPOSITORY" \
       --json number,state --jq 'select(.state == "OPEN")' \
       >/dev/null 2>&1 && [ -n "$(gh pr view "$BRANCH" \
       --repo "$GITHUB_REPOSITORY" --json state --jq '.state')" ]; then
  ```
  Or simpler: use `gh pr list --head "$BRANCH" --state open --json number`
  and branch on whether the result array is empty.

- **When it triggers:** Any time a `release-docs/<version>`
  branch gets regenerated AFTER its PR has merged. Two known
  paths:
  - **Recovery dispatches** (this incident): fixing content bugs
    after the FINAL cut merged.
  - **Post-merge conductor re-fires** that update release-docs
    for a version that already shipped (edge cases in future
    workflow paths).

- **Related:** G20's recovery path via `openemr-rel-update` is
  the concrete trigger that surfaced G23; but G23 is independent
  and generic to the upsert-pr contract. Even after G20 lands
  (schema + jq + emitter fix), G23 remains until upsert-pr is
  hardened.

### G24 — Demo page version references are manually maintained  *(discovered 2026-07-09, SHIPPED 2026-07-10)*

**STATUS: SHIPPED 2026-07-10** as openemr/website-openemr#185.
Implements the render-time Hugo shortcode option (preferred
design captured below): new
`layouts/shortcodes/current-stable-version.html` reads
`data/releases.json`, filters for `status: FINAL`, sorts by
version descending, and returns the highest as a plain string.
Replaces three hardcoded `8.2.0` references in
`content/demo/_index.md` (H1 heading + two table rows) with
`{{< current-stable-version >}}`. Prerelease-only versions
(status != FINAL) are ignored so an aborted cut like v8_1_0
doesn't briefly become the "current stable" between its cut
and the next real release. Empty fallback on no-FINAL entries
(data-corruption case) rather than a hardcoded default -- makes
the corruption visible fast rather than silently masking it.


- **What:** website-openemr's `content/demo/_index.md` hardcodes
  the current-stable OpenEMR version in three places (as of the
  8.2.0 cycle):
  - H1 heading — `# Fully Working OpenEMR 8.2.0 Demo`
  - Main demo table row — `| OpenEMR 8.2.0 Main Demo | ... |`
  - Portal demo table row — `| OpenEMR 8.2.0 Portal Demo | ... |`

  The URLs, credentials, and alternate/portal demo entries are
  version-agnostic and don't change per release. Only the three
  version strings need updating each release cycle.

- **Manual bump for 8.2.0 (2026-07-09):** landed via
  openemr/website-openemr#183 as a straight-through
  `s/8.0.0/8.2.0/g` on the three references. Was 8.0.0 before
  because the 8.1.0 prerelease cycle was not a public release
  (G13 backstory), so the previous shipped version was 8.0.0.

- **Automation design (two options):**
  1. **Data-driven at render time.** Replace the hardcoded
     version strings with a Hugo shortcode that reads
     `.Site.Data.releases`, picks the highest-version FINAL
     entry, and renders the version into the heading/table
     rows. Future bumps happen automatically the moment a new
     FINAL entry lands in `data/releases.json` (via a
     release-docs PR merge). Single source of truth, no
     workflow logic needed.
  2. **Auto-updated at release-docs dispatch time.** Have
     `release-docs.yml` detect when a new FINAL version has
     shipped and rewrite the demo page's version strings as
     part of the existing per-version content generation.
     Requires the workflow to touch content/demo/_index.md
     during a dispatch it currently doesn't touch, plus a
     "did anything change?" check to avoid empty commits.

  **Preference: option 1.** Cleaner separation (workflow keeps
  its per-version scope; layout keeps rendering responsibilities;
  data drives). Also handles the "prerelease was cut but never
  shipped" case gracefully — `data/releases.json` already knows
  what's actually FINAL (per G13's manifest-aware behavior), so
  the demo page would auto-skip prereleases without any
  additional logic.

- **Related:** G6 (demo_farm_openemr auto-derivation goal —
  same theme: derive downstream state from upstream shipped
  versions instead of hand-editing) applies the same principle
  to demo_farm_openemr's `ip_map_branch.txt` +
  `demoLibrary.source`. G24 is the website-side analogue.

### G25 — Copilot appears as a contributor in generated acknowledgements  *(discovered 2026-07-09, SHIPPED 2026-07-10)*

**STATUS: SHIPPED 2026-07-10** as openemr/website-openemr#186.
Extended `AcknowledgementsGenerator`'s filter beyond the `[bot]`
suffix rule (from #172) to also drop authors whose name is an
exact-match member of a hand-curated `NON_HUMAN_NAMES` blocklist
in the class. Initial blocklist entry: `Copilot`. Filter method
renamed `filterBots()` → `filterAutomatedAuthors()` to reflect
the broader scope. Tests updated + two new cases added (positive:
Copilot dropped, humans preserved; negative: only exact full-name
match triggers the block — `Copilot Enthusiast` and `copilot`
both preserved). Prospective fix; the already-landed
`content/acknowledgements/8.2.0.md` (via #181's recovery
dispatch) is unaffected by this change and needs a separate
touch-up (hand-edit or re-dispatch) if the 8.2.0 page is to
lose the Copilot entry too.


- **What:** website-openemr's `gen-acknowledgements.php` picks up
  `Copilot` as a contributor name in the acknowledgements page.
  Concrete for 8.2.0's just-landed acknowledgements page
  (`content/acknowledgements/8.2.0.md`, via #181):
  ```text
  - Copilot (16 commits)
  ```
  Copilot is not a person — it's the GitHub Copilot / VSCode
  Copilot commit author string that some contributors leave in
  their commit author field instead of their own name. Crediting
  it in the release acknowledgements is wrong on two axes: not a
  real contributor, and duplicates the actual human author who
  authored the same commits under a different name in other
  commits.

- **Related to but distinct from:** website-openemr#172 (which
  landed earlier — filters `[bot]` suffix from acknowledgements
  authors). That filter catches obvious bot accounts
  (`github-actions[bot]`, `dependabot[bot]`, `openemr-release-
  bot[bot]`, etc.) via the `[bot]` marker in author name. Copilot
  doesn't have a `[bot]` marker on GitHub — its commits appear
  under a bare `Copilot` name string — so the existing filter
  misses it.

- **Fix:** Add `Copilot` to the acknowledgements author blocklist
  in `gen-acknowledgements.php` (alongside the `[bot]` filter
  from #172). Consider making the blocklist a hand-curated list
  rather than pattern-only so future non-`[bot]` non-humans
  (LLM assistants, other IDE tools) can be added by name as
  they appear.

- **Recovery for 8.2.0:** The acknowledgements page landed via
  #181 already has the Copilot entry. Two options:
  1. Land the fix on gen-acknowledgements.php + re-dispatch
     `openemr-rel-update` for 8.2.0 → new PR (working around
     G23's upsert-pr-vs-merged issue via manual PR create) →
     merge.
  2. Hand-edit `content/acknowledgements/8.2.0.md` on master to
     drop the Copilot line (small one-line PR).
  Option 2 is expedient; option 1 also validates the filter fix
  end-to-end for future releases.

### G26 — `arduino/setup-task@v2` rate-limit failure on release announcements  *(discovered 2026-07-08, SHIPPED 2026-07-10)*

**STATUS: SHIPPED 2026-07-10** as openemr/openemr-devops#854
(6 workflows: build-patch, build-release, build-release-on-tag,
release-announcements, release-permissions-check, ship-release —
all bumped to v3 and wired with `repo-token: ${{ secrets.GITHUB_
TOKEN }}`) plus openemr/website-openemr#188 (release-docs.yml +
release-docs-ci.yml — bumped to v3; `repo-token` was already
wired on the website side so only the version bump was needed
there). Dependabot's #165 proposing the same website-openemr
version bump was superseded by #188 and auto-closed on merge.
Authenticated API calls now use the per-token 5000/hr budget
instead of the shared-IP anonymous 60/hr quota that failed the
v8_2_0 tag-push cascade. Also clears the Node.js 20 deprecation
warning that appeared on every v2 usage.


- **What:** openemr/openemr-devops's `Release Announcements
  (drafts)` workflow (fires on `openemr-tag` repository_dispatch,
  runs on tag-push cascades) uses
  `uses: arduino/setup-task@v2` to install the `task` CLI. The
  v2 action makes UNAUTHENTICATED GitHub API calls to download
  the Task binary release. Shared-IP runner pools can exhaust
  the anonymous 60/hr rate limit — resulting in job failure.

- **Concrete failure (2026-07-08):** Run 28973848333 fired from
  the v8_2_0 tag creation at 20:35Z. Failed at the `Install
  Task` step with:
  ```text
  ##[error]API rate limit exceeded for 52.159.229.55. (But
  here's the good news: Authenticated requests get a higher
  rate limit...)
  ```
  Draft announcements for 8.2.0 were not rendered. Recoverable
  by workflow rerun (rate limits reset hourly), but the release
  cadence shouldn't depend on getting lucky with runner IP
  quota.

- **Fix:** Bump the action to `arduino/setup-task@v3` and pass
  a token so its API calls are authenticated (5000/hr per-token
  budget). v3 accepts a `repo-token` input for this purpose;
  the default `secrets.GITHUB_TOKEN` is sufficient.
  ```yaml
  - uses: arduino/setup-task@v3
    with:
      version: 3.x
      repo-token: ${{ secrets.GITHUB_TOKEN }}
  ```
  v3 is also Node.js 24 native — clears the "Node 20
  deprecation, forced to Node 24" warning that also appears in
  the failed run's log.

- **Related consumer:** website-openemr has the analogous
  `arduino/setup-task@v2` dependency; dependabot opened #165
  there (bump to v3) as of 2026-07-04. Same fix pattern applies
  — merge that + wire `repo-token`, and audit other repos
  (demo_farm_openemr, website-openemr-files) for the same
  action usage.

- **Trigger surface:** any release path that fires the release
  announcements workflow. Tag pushes, manual dispatches, and
  cascades from other workflows.

### G27 — Release announcement templates need content/style review  *(discovered 2026-07-09; template location updated 2026-07-20)*

- **What:** After G26's rerun of the Release Announcements
  (drafts) workflow succeeded on 2026-07-09, the rendered
  drafts revealed content/style issues across all channel
  templates. **Templates moved 2026-07-19** with the announcements
  slice (openemr/website-openemr#192-#200 + devops#861 delete);
  they now live at
  `openemr/website-openemr/tools/release-docs/templates/announcements/`:
  - `chat.md.twig` (community/Slack/Discord)
  - `facebook.txt.twig`
  - `forum.md.twig`
  - `linkedin.txt.twig`
  - `mail.html.twig` + `mail.subject.txt.twig`
  - `x.txt.twig` (Twitter/X)
  - `step-summary.md.twig` (GitHub Actions job summary)

  Only forum.md.twig content received a substantive refresh so far
  (openemr/openemr-devops#853 landed 2026-07-15 pre-migration, synced
  post-migration via openemr/website-openemr#198). The other six
  templates still carry the pre-review content G27 was filed against.

- **Fix:** Per-template review pass. Concrete gaps to enumerate
  as maintainer works through each template — capture the
  actual per-template diffs here once identified so this gap
  can be broken up into per-channel PRs.

- **Related:**
  - G26 (rate-limit fix) is a workflow-plumbing gap; G27 is a content
    gap. Both surface on the same release-announcements pipeline.
  - openemr/website-openemr#197 tracks the mandatory `--dry-run` +
    golden-fixtures design constraint for the future channel-poster
    automation. G27's per-template freeze produces the golden fixtures
    that #197 requires — the two gaps compose: land G27's content
    review first, snapshot the results as golden fixtures, then #197's
    poster tests byte-compare their dry-run output against those.
  - openemr/website-openemr#204 sequences #197 behind (a) devops→core
    migration completion and (b) release-artifact testing pipeline.
    Brady's stretch goal is to squeeze at least the forum poster into
    the rel-830 window if prereqs move quickly — G27 is on the
    critical path for that.

### G28 — Master-side finalize PR requires a post-tag auto-update before merge; ordering isn't documented or enforced  *(discovered 2026-07-08, captured 2026-07-10, SHIPPED 2026-07-11)*

**Status: SHIPPED on master via openemr/openemr#12889 and on rel-820 via openemr/openemr#12891** (byte-identical patch-id parity after force-pushing a clean re-cherry-pick once #12892 landed G20 on rel-820 — the one-line divergence around G20's `--prev-release` wiring went away).

- **What:** The full "ship a release" sequence has two conductor
  PRs whose ordering is non-obvious:
  1. **Release-prep PR on the rel branch** (e.g., #12742
     — `chore(release): prep 8.2.0` targeting rel-820).
     Merging this triggers the annotated tag creation.
  2. **Finalize-on-master PR** (e.g., #12767 —
     `chore(release): finalize 8.2.0 on master` targeting
     master). Auto-opened by the conductor **during** the
     release-prep phase with preview content (release-targets.yml
     rotation as it will look post-ship). This PR must be
     **auto-updated one more time** by the conductor after the
     rel-branch PR merges + tag is created, so that its content
     reflects the actual just-shipped state (docker_tags slot
     shuffle, openemr_version_ref pinned to the just-created
     tag, etc.). **Only after that post-tag auto-update is the
     finalize PR safe to merge.**

- **Concrete 8.2.0 timeline:**
  - 20:33Z — #12742 (release-prep 8.2.0) merged into rel-820
  - 20:35Z — `v8_2_0` tag created by post-merge conductor
  - 20:37Z — #12767 (finalize on master) force-pushed by
    openemr-release-bot with the post-tag update
    (independently affected by G16, but that's the update
    event in question)
  - Only after 20:37 is #12767's content correct-shape to
    merge to master

- **Ordering hazard:** Nothing in the workflow surface
  currently signals "wait for the post-tag auto-update before
  merging this finalize PR." A maintainer looking at #12767
  during the release-prep window (before tag creation) sees a
  green PR with preview content and could merge it — landing
  the pre-shipping preview on master instead of the actual
  shipped state.

- **Fix options:**
  1. **UI signal on the finalize PR body:** conductor renders
     the PR body to include a state indicator — e.g.,
     `Status: WAITING_FOR_TAG` before rel-branch PR merges;
     `Status: READY_TO_MERGE` after post-tag auto-update.
     Simple, human-readable, doesn't block anything but makes
     the ordering explicit.
  2. **Merge gate via GitHub required check:** conductor
     writes a status check on the finalize PR that stays
     "pending" until the post-tag auto-update fires, then
     transitions to "success." Branch-protection rule requires
     this check → PR literally can't merge early. Stronger but
     needs branch-protection change.
  3. **Draft state:** open the finalize PR in `draft: true`
     during the release-prep phase, and flip to
     `ready-for-review` in the post-tag auto-update event.
     Matches existing conductor patterns (release-docs uses
     draft state as a maintainer-review gate) and requires
     no branch-protection change.

  **Preference: option 3.** Reuses an existing UX signal
  maintainers already understand ("draft = not ready");
  aligns with the release-docs draft-gate pattern; needs no
  branch-protection touch. Also serves as a natural indicator
  for G16-related recovery scenarios: if the post-tag update
  overshoots (as it did for 8.2.0), the draft state gives
  time to correct before the maintainer flips-and-merges.

- **Actual fix (2026-07-08, PR #12889):** Deeper investigation
  revealed the ordering hazard was compounded by a regression
  the G16 fix introduced: the Layer 2 gate (`$v_tag == '-dev'`)
  now correctly skips the prep job on the release-prep PR merge
  push, but the prep job re-firing on that push was what
  previously refreshed the release-finalize PR with post-tag
  content. Under the G16 fix that refresh never happens, so
  the release-finalize PR is permanently stuck with preview
  state and merging it would land the pre-shipping rel-branch
  tip ref on master instead of the just-created annotated tag.
  Fix: fold the master-scope mutator + peter-evans PR update
  work into the `finalize` job (which fires on the release-prep
  PR merge and creates the tag), so post-tag content lands on
  the partner PR by the time a maintainer sees it. Adds
  `gh pr ready` (peter-evans's `draft: false` doesn't unset
  existing draft state) + `gh pr comment` for the "ready to
  merge to master" maintainer signal. Combines option 3
  (draft-state UX) with fixing the underlying refresh
  regression.

- **Related:**
  - G16 (conductor overshoots to next patch version) — the
    post-tag auto-update this gap describes is exactly where
    G16's wrong-content surfaces.
  - G23 (`workflow:upsert-pr` doesn't distinguish open vs
    merged PRs) — same theme: silent
    conductor-vs-maintainer coordination issues in the
    release-prep / release-docs PR lifecycle.

### G29 — Docs PR must be manually marked Ready before `ship-release.yml` can merge it  *(discovered 2026-07-21 during Phase 3b design, SHIPPED 2026-07-22)*

**STATUS: SHIPPED 2026-07-22** as openemr/website-openemr#207
(release-docs.yml auto-flip step). Delivered as scoped: new
`Flip docs PR out of draft (openemr-tag only)` step in
`release-docs.yml` fires after the upsert-pr step on
`openemr-tag` events (test-mode-guarded via `steps.mode.outputs.test`;
isDraft-guarded via `gh pr view --json isDraft` probe for
re-fire idempotence). `workflow:upsert-pr` task also updated to
drop the `(DRAFT)` suffix from the PR title on `openemr-tag` so
the visible title tracks the actual draft flag. Signal comment
posted on the flip so semi-auto operators see "PR is now ready
for merge."

- **What (pre-close):** The `release-docs/<version>` PR on
  `website-openemr` was opened as a GitHub **draft** by
  `release-docs.yml` (draft state = pre-tag content still
  accumulating), and stayed draft indefinitely. On the post-tag
  `openemr-tag` dispatch the PR's tree was updated to reflect
  shipped state, but the draft flag never flipped. Full-auto
  `ship-release.yml` (per Phase 3b, #13098) polls each downstream
  PR's readiness via `gh pr view --json isDraft,mergeStateStatus`
  after conductor merge — the docs PR's stuck-draft state
  blocked full-auto merge until an operator flipped it manually in
  the GitHub UI. Semi-auto operators still had to do the same flip
  before merging manually.

- **Original design constraint (from RELEASE_PROCESS.md automation
  gaps step 9, tracked at openemr-devops#761):** the ask was
  originally framed as "auto-mark Ready BEFORE
  `ship-release.yml` is dispatched" because the pre-Phase-3b
  ship-release checked readiness at *preflight* (before conductor
  merge), and `openemr-tag` is emitted only AFTER the conductor
  merge — so on-`openemr-tag` flip would be too late. Phase 3b's
  3-PR shape (#13098) moved the docs PR's readiness check from
  preflight to a *post-conductor* wait, which made on-
  `openemr-tag` the exact right moment: conductor merge fires
  `openemr-tag`, docs workflow processes it (updating the PR's
  tree + flipping to Ready), full-auto ship-release's wait polls
  and clears.

- **Actual fix (2026-07-22, PR openemr/website-openemr#207):**
  - New `Flip docs PR out of draft (openemr-tag only)` step in
    `release-docs.yml` gated on
    `event == 'openemr-tag' && test != 'true'`. Looks up the PR
    by branch (`release-docs/<version>`), extracts `number` +
    `isDraft` in one `gh pr list --json` call, and if
    `isDraft` is true: calls `gh pr ready`, then posts a signal
    comment. If `isDraft` is already false (re-fire of
    `openemr-tag`), skips silently — the step is idempotent.
  - `workflow:upsert-pr` task updated to vary the title by
    event: `openemr-tag` → `release-docs: OpenEMR X.Y.Z`;
    `rel-cut` / `rel-update` → `release-docs: OpenEMR X.Y.Z
    (DRAFT)`. Keeps the visible title consistent with the draft
    flag.
  - No branch-protection change required (matches G28's
    preferred option 3 pattern: draft-state UX gate, not a
    required-status-check gate).

- **Related:**
  - G28 (master-side finalize PR post-tag auto-update + draft-
    flip). Same underlying pattern: draft state as maintainer-
    review + automation-wait gate, flipped by an event-gated
    auto-update step. G28's option-3 design reasoning explicitly
    referenced "release-docs draft-gate pattern" as an existing
    UX signal maintainers understand — this gap fills in the
    other half of that pattern (the auto-flip event).
  - RELEASE_PROCESS.md automation gaps step 9 — closed as part
    of this work (see the closure annotation on that table row).
  - Workstream 7 Phase 3c — this gap is the Phase 3c deliverable.

### G30 — Release-prep smoketest / release event burns 100-300+ App API calls; rate-limit exhaustion is a real exposure  *(discovered 2026-07-23 during Workstream 7 close-out, SHIPPED 2026-07-23)*

**STATUS: SHIPPED 2026-07-23** as
[openemr/openemr#13146](https://github.com/openemr/openemr/pull/13146)
(structural batching half only; rate-limit-aware-backoff half
explicitly skipped as obsoleted by the ~96% API-call reduction —
see the two-fix framing below). `GitHubApi::prsForCommits()` now
batches 25 SHAs per query via `gh pr list --search` (GraphQL, not
REST — REST `/search/issues` has a 256-char query cap that limits
to 4-5 SHAs/batch). A 200-commit release-prep changelog build
drops from ~200 API requests to ~8. Combined with #13141's retry
loop (still in place as belt-and-suspenders for isolated flakes),
the release App installation is now well-defended against both
single-request flakes and sustained rate-limit exhaustion.

Implementation notes worth capturing (not obvious from the code):
- `gh pr list --json author` returns `app/dependabot` for bot users
  where REST returns `dependabot[bot]`. Normalized inside
  `prsForCommits()` so `ChangelogGenerator::DEPENDABOT` /
  `RELEASE_BOT` constants continue to match without any
  downstream change.
- Explicit `sha:X OR sha:Y` search syntax used rather than
  bare-SHA space-separated terms; empirically both worked but
  GitHub's search docs don't spec `sha:` qualifier multi-value
  behavior, and generic search terms are AND by default.
- `.author.login // ""` jq default handles deleted-GitHub-user
  PRs (`author: null` in the response) — orphaned merged PRs
  still surface in the changelog.

- **What:** `changelog.php` (invoked by `openemr:release-prep` and by
  the `openemr:release-prep smoketest against rel-820` CI job) walks
  every commit between the previous release tag and the target branch
  HEAD, and for each commit calls
  `gh api /repos/openemr/openemr/commits/{sha}/pulls` to resolve the
  associated PR. A typical rel-branch delta of 100-300+ commits
  produces one API call per commit, plus paginated milestone/advisory
  lookups. All calls share the release GitHub App installation's
  **5000 requests/hour** quota. Discovered when both #13141 (retry
  fix) and #13144 (author-sweep) smoketest runs failed on the same
  day with `HTTP 403 API rate limit exceeded for installation` — the
  retry logic in GitHubApi (see #13141) correctly attempted 3 times
  and gave up, but retry doesn't help against sustained exhaustion.

  Today's exhaustion is likely a one-time artifact of concurrent
  test load (multiple PRs, force-pushes, CodeRabbit auto-review,
  interactive `gh` calls). But the underlying exposure is real: a
  release event fires a chain
  (release-prep + ship-release + build-release + downstream dispatches
  to website-openemr + demo_farm_openemr), all sharing the same
  installation quota. On a rel branch with a large delta since the
  last tag, a single event could plausibly consume 60-80% of the
  hourly budget on its own — and any concurrent activity (dependabot
  PR wave, rabbit review flurry, another operator's smoketest) tips
  it over.

- **Retry PR (#13141) helps but doesn't solve this:**
  Linear backoff on 3 attempts (1s + 2s) absorbs isolated
  single-request flakes (empty JSON body, brief 5xx, jq parse errors
  on empty stdin). It's insufficient for sustained 403 responses
  from GitHub's rate-limiter, which include an
  `x-ratelimit-reset` header naming the wall-clock second when the
  budget refills — often minutes away.

- **Discovery-time fix framing (batching landed; rate-limit backoff
  explicitly skipped — see STATUS block above for the shipped state):**

  1. **Rate-limit-aware backoff (`runGh()` enhancement).**
     When `gh` exits non-zero with stderr matching the
     "API rate limit exceeded" signature, parse the
     `x-ratelimit-reset` header (via `--include` on the failing
     call, or a separate `gh api /rate_limit` probe) and sleep
     until that wall-clock second before the next retry. Fall
     back to the current linear backoff for non-403 failures.
     Adds worst-case minutes of delay but converts guaranteed-fail
     retries into eventually-succeeding retries. **Not shipped:**
     obsoleted by the ~96% API-call reduction from batching
     (fix #2); the practical rate-limit exposure is now far below
     the point where backoff pays for itself. Left here as a
     candidate re-open if a future release scenario reintroduces
     bursty per-commit API traffic.

  2. **Batch commit→PR resolution.** **SHIPPED as #13146** — see
     STATUS block for the shipped implementation. Original design
     called for `gh pr list --search "sha:A sha:B sha:C ..."`
     with ~50-100 SHAs per query; the actual implementation uses
     25/batch via GraphQL (REST search's 256-char query cap made
     the larger batches impractical). A 200-commit delta dropped
     from ~200 API calls to ~8, matching the "bigger win"
     framing at design time.

- **Related:**
  - #13141 (GitHubApi retry helper) — the retry loop these two
    improvements extend. The `runGh` seam design was chosen with
    exactly these follow-ups in mind (rate-limit-aware backoff
    lives inside the existing loop; batching changes only the
    caller shape, not the retry primitive).
  - Workstream 7 Phase 3b (#13098) — three-PR ship-release
    orchestration; conductor merge fires `openemr-tag`, which is
    the event that triggers most of the downstream API-consuming
    chain.
  - RELEASE_PROCESS.md — release-event chain documentation
    (release-prep → ship-release → build-release → dispatches);
    worth adding a "rate-limit budget" note once these fixes land.

### G31 — rel-830 cut surfaced 6 latent release-mechanism regressions in cascade  *(discovered 2026-08-12, all SHIPPED 2026-08-12)*

**STATUS: SHIPPED 2026-08-12** as a same-day batch of 6 fixes (plus
2 rel-830 cherry-picks and a docs update). Consolidated here because
the findings share a single trigger event and related root causes,
not to hide the individual bugs — see each PR link below for the
full forensic.

rel-830 was the first branch cut since PR #13287 (composite-action
extraction, 2026-07-30) and related refactors landed. Multiple latent
bugs surfaced in cascade as the branch-cut automation, release-prep
conductor, acceptance dispatches, and downstream byte-identical sync
fired for the first time against the new rel branch. Two failed cuts
+ a `git push --delete` recovery were needed before rel-830 stayed
put; both branch-cut PRs eventually merged same day.

**Findings + fixes (in the order they surfaced):**

1. **[#13480](https://github.com/openemr/openemr/pull/13480)** —
   Sparse-checkout leak in `branch-cut-automation.yml` +
   `patch-prep-automation.yml`. The initial sparse checkout of only
   `.github/actions/generate-app-token` left
   `.github/actions/setup-php-composer/action.yml` unmaterialized,
   and the subsequent full `actions/checkout@v7` of master didn't
   reliably restore it (`git sparse-checkout disable` clears the
   config but files never written on the first pass don't reappear
   when the second target is byte-identical at those paths). Same
   PR also added `GH_TOKEN: ${{ github.token }}` to the three
   `Run release-prep mutators` steps in `release-prep.yml` —
   `ChangelogMutator`'s `GitHubApi` shells out to `gh api compare`
   which refuses to run under GitHub Actions without `GH_TOKEN`
   in env. Both bugs shipped in #13287 (composite-action extraction).

2. **[#13486](https://github.com/openemr/openemr/pull/13486)** —
   `LOCAL_TAG="openemr/openemr:pr-built"` in `acceptance-docker.yml`
   combined with the compose override's
   `image: openemr/openemr:${OPENEMR_TAG:-latest}` to produce
   `openemr/openemr:openemr/openemr:pr-built` — invalid Docker
   reference. Same PR also added `branches-ignore` to `push:`
   triggers on `acceptance-docker.yml` +
   `acceptance-package.yml` for release-mechanism bot branches
   (`branch-cut/**`, `patch-prep/**`, `release-prep/**`,
   `release-finalize/**`) — peter-evans/create-pull-request pushes
   to those branches AND opens a PR in one motion, and both events
   were firing the acceptance workflows with different
   `build_locally` resolutions (the push run silently tested
   Docker Hub's published image, not the PR-built one).
   LOCAL_TAG bug shipped in #13163 (Phase 2.5 build-from-codebase).

3. **[#13487](https://github.com/openemr/openemr/pull/13487)** —
   `shopt -p nullglob dotglob` exits 1 when any listed option is
   disabled (the default bash state). The
   `extract_zip_flattening_single_top_level_dir` helper captured
   stdout of `shopt` into a variable and dropped the exit status
   on the floor of the command substitution — under caller
   `set -e` the script terminated silently at that line (stderr
   was empty because the exit status was the only signal). Every
   `.zip` cell on the `build_locally` path died silently past the
   `==> Extracting into ...` echo. Fix: `|| true` on the shopt
   capture. Added regression test that runs the helper directly
   under `set -euo pipefail` (bypasses the existing `run_extract`
   wrapper, which doesn't use `set -e` — the reason 16 prior
   tests all passed while production died). Bug shipped in #13287
   (shopt-leak fix that reused #13286's helper).

4. **[#13496](https://github.com/openemr/openemr/pull/13496)** —
   `BranchCutReleaseTargetsMutator::renderRelRowLines()` never
   emitted `gate_with_acceptance: true` for freshly-cut rel
   rows. Omission — Phase 12 (#13332, 2026-08-01) introduced the
   flag and back-patched every existing row in
   `release-targets.yml`, but the mutator (2026-06-30) was never
   updated. #13484's diff showed the new rel-830 row missing the
   flag; if merged as-is, docker-release-orchestrator would have
   silently downgraded rel-830's publishes off the acceptance gate.

5. **[#13499](https://github.com/openemr/openemr/pull/13499)** —
   Byte-identical manifest gap: `src/Common/Command/ReleasePrep/**`
   was byte-identical enforced, but the parallel isolated-test
   tree at `tests/Tests/Isolated/Common/Command/ReleasePrep/**`
   (PSR-4 mirror where every mutator's unit test + fixture lives)
   was not. Byte-identical sync of the mutator PHP from #13496 to
   rel-820 (openemr/openemr#13498) propagated only the production
   file — test + fixture stayed at pre-#13496 content, so
   rel-820's isolated tests failed on the mismatch. Fix: add the
   missing manifest entry.

6. **[#13509](https://github.com/openemr/openemr/pull/13509)** —
   Sparse-checkout leak (same as #13480's finding) also present
   in `notify-release-targets-changed.yml`, `build-patch.yml`,
   `build-release.yml`, `ship-release.yml`,
   `reusable-publish-release.yml`. #13480 only patched the two
   workflows that were failing at that moment;
   `notify-release-targets-changed.yml` fired on the rel-830
   master-side merge later in the day and hit the identical
   failure. Same fix (expand initial sparse pattern) applied to
   all 5.

**Cherry-picks + docs update (not counted above):**
- [#13489](https://github.com/openemr/openemr/pull/13489) —
  cherry-pick of #13480 + #13486 + #13487 fixes onto rel-830 to
  unblock the branch-cut PRs (rel-830 was cut before byte-
  identical sync could target it).
- [#13503](https://github.com/openemr/openemr/pull/13503) —
  same, for #13496 mutator fix + #13499 manifest addition.
- [#13508](https://github.com/openemr/openemr/pull/13508) —
  documented the branch-cut PR merge order (rel-side first)
  in RELEASE_PROCESS.md; landing master-side first would silently
  ship a broken rel-branch docker image because
  `docker-release-orchestrator.yml` fires on that push and
  dispatches a rel-branch build against a rel-branch tip that
  hasn't yet received its rel-side mutations.

**Root causes (all instances):**
- **#13287 landed structural infrastructure changes** (composite-
  action extraction; sparse-checkout pattern; shopt-preservation
  in the extract-zip helper) with a "next release-mechanism firing
  will validate this" test plan (per its own PR body). That firing
  was rel-830's cut, ~2 weeks later, and it surfaced 3 distinct
  bugs at once (findings 1, 3, and 6 above all trace back).
- **#13332 (Phase 12) added a new mandatory field to
  release-targets rows** and back-patched existing rows, but never
  updated `BranchCutReleaseTargetsMutator` to emit the new field
  going forward (finding 4).
- **Byte-identical config for release-mechanism tests** never kept
  pace with production code coverage additions (finding 5).

**Systemic lesson:** every rel-branch cut is an integration event
that exercises multiple workflow shapes not covered by the daily
CI. Latent bugs accumulate between cuts (2 weeks to a few months
apart) and surface as a cascade. The existing
`release-mechanism-smoketest.yml` covers `openemr:release-prep
--scope=rel` against rel-820 but not the branch-cut workflow shape
(sparse checkout + composite resolution), not the acceptance
dispatch paths (LOCAL_TAG, extract-zip), and not the byte-identical
enforcement of test fixtures. Expanding smoketest coverage — or
scheduling a periodic dry-run branch-cut against a throwaway rel
branch — would catch these bug classes at land time instead of
next-cut time. Left as a follow-up rather than a same-day fix.

**Also observed (deferred):** flex-image webpack build fails
intermittently with `Can't find stylesheet to import:
../../public/assets/bootstrap-rtl/scss/bootstrap-rtl`.
Root cause: `napa` fetches `bootstrap-rtl` from a GitHub URL
zip during `postinstall`, silently fails on network flakes,
leaving `public/assets/bootstrap-rtl/` empty for the webpack
build inside the flex container.
`docker-test-container-functionality.yml` on master's daily runs
has been failing since ~2026-07-02 (over a month at time of
writing) with cascading test failures (Fresh Install, Manual
Setup, Redis, k8s-admin) all rooted in the same missing-asset
issue. Not in rel-830 scope; belongs to its own gap.

### G32 — Branch-cut PR content pins at open time and doesn't rebase; long-blocker windows drop intervening master commits from the new rel branch  *(discovered 2026-08-16, follow-up)*

**STATUS: partial remedy via [#13589](https://github.com/openemr/openemr/pull/13589)** (migration-file moves to unbreak the shipped-8.3.0 → 8.4.0 upgrade path); root-cause auto-rebase / post-cut sweep still to design.

Surfaced during post-rel-830 review of two apparent bugs:

- **#13490** (feat(care-plan): engagement category, merged 2026-08-13 09:43 PDT) targeted `sql/8_2_0-to-8_3_0_upgrade.sql` even though master was already 8.4.0-dev by then. Reasonable at author-time — the file was left populated on master because the rel-830 branch-cut kept it in place; the empty template for the new dev cycle was created as `sql/8_3_0-to-8_4_0_upgrade.sql` in the same cut, but that file was silently the correct target and the misdirection wasn't caught in review.
- **#13374** (feat(audit): api_log.client_id) and **#13504** (perf(db): memoize schema introspection) merged to master on 2026-08-12 at 21:35 and 22:24 UTC respectively — BEFORE the rel-830 cut PRs merged (22:44/22:46) but AFTER the cut PRs' fork point from master (`49e903f3ac`, 08:12 UTC on 2026-08-12). Both authors also targeted `sql/8_2_0-to-8_3_0_upgrade.sql` (correct for master AT their merge time), but neither commit made it to rel-830.

**Root cause (the reason #13490's migration ended up in the wrong file, and the same shape applies to #13374's migration):** the "file-rename dance" at rel-830 cut created the empty `sql/8_3_0-to-8_4_0_upgrade.sql` correctly but left `sql/8_2_0-to-8_3_0_upgrade.sql` populated on master (that's the intended shape — it's what shipped to rel-830). Post-cut PRs authored against master saw an existing populated file for `8_3_0` and reasonably targeted it without noticing the new empty template was the correct scheduling. There's no review-time signal (lint, CI check, or PR template reminder) that redirects post-cut migration authors to the newly-created next-cycle upgrade file.

**Confirmed defect (what #13589 fixes):** three migrations (#13374's `api_log.client_id`, #13490's `plan_engagement_category`, and — as a corollary of the same file-rename-dance omission — anything else that would land in that leftover 8_2_0-to-8_3_0 file post-cut) ended up in the wrong upgrade file on master. This creates a **shipped-8.3.0 → 8.4.0 upgrade path gap**: users upgrading from the shipped 8.3.0 to 8.4.0 would run only `sql/8_3_0-to-8_4_0_upgrade.sql`, which was empty. Their 8.4.0 code (which references `api_log.client_id` and the care_plan column) would attempt to INSERT/query columns that don't exist. Not a bug on 8.3.0 itself (rel-830 doesn't ship either feature's code or schema, so nothing tries to touch non-existent columns), but a real bug on the 8.3.0 → 8.4.0 upgrade path. #13589 moves all three migrations from `sql/8_2_0-to-8_3_0_upgrade.sql` to `sql/8_3_0-to-8_4_0_upgrade.sql` on master, closing the gap.

**Contextual observation (not a defect, worth flagging):** the branch-cut PRs (rel-side #13482 + master-side #13484) snapshot master's tip at PR-open time and don't auto-rebase against master. On 2026-08-12 both cut PRs opened at 08:21-08:22 UTC based on the tip of master at that moment, sat for ~14 hours while G31's cascade of 6 blocker PRs shipped, and merged at 22:44/22:46 UTC without a rebase. Commits merged to master in that window (including #13374 at 21:35 UTC and #13504 at 22:24 UTC) exist on master but not on rel-830. This is **not automatically a bug** — the rel-side branch is intentionally isolated from post-fork master, and post-fork commits generally belong on master's next-cycle line (8.4.0) rather than being retroactively pulled into the shipping 8.3.0. In this specific case, #13374's `api_log.client_id` migration was file-targeted for 8.3.0 by its author, but whether it should ship in 8.3.0 vs 8.4.0 is a scoping decision, not a mechanical "carry every intervening commit onto rel-830" one. Verified via `git merge-base --is-ancestor` + PR-number grep + cherry-pick trailer search that neither #13374 nor #13504 has any presence on rel-830.

**Fix directions (require explicit release-scope signal, not mechanical carry-over):**
- **Post-cut PR template / lint that redirects migration authors to the newly-created next-cycle upgrade file.** A commit-time check that compares `version.php`'s current `$v_minor` against the target upgrade file's version prefix would catch the misfile at PR-open time. This is the load-bearing fix — it prevents the master-file misplacement class of defect (the actual gap this PR closes).
- **A durable release-scope signal on each PR** (label, milestone, or PR-template checkbox — "intended for shipping in X.Y.Z"). A post-cut sweep would enumerate PRs marked for the just-shipped release that landed after fork-point but weren't in the cut, and prompt for explicit backport review per candidate. Not a mechanical "sweep all sql/ or docker/ changes" — those routinely include 8.4.0-scoped work that belongs on master only.
- **Auto-rebase the branch-cut PR only when the operator explicitly opts in.** If the cut PR sits waiting on blocker fixes and the operator wants to carry intervening master commits, they should be able to trigger a rebase (re-run of the branch-cut mutator against master's fresh tip). Default: no rebase. Complication: `peter-evans/create-pull-request` force-pushes.

Left as follow-up rather than a same-day fix. #13589 remedies the confirmed defect (migration file misplacement + 8.3.0 → 8.4.0 gap for the three known migrations). The systemic fixes above address the shape but require design work; none of them auto-backport arbitrary post-fork commits onto rel-830.

### G33 — First automated ship (8.3.0) surfaced 7 latent preflight-deadlock gates in cascade  *(discovered 2026-08-17 through 08-18, all SHIPPED 2026-08-18)*

**STATUS: SHIPPED 2026-08-18** as an emergent same-day-plus-next-day batch of 7 code fixes + 1 config change + 1 misfiled-migration cleanup. Consolidated here because every finding shares the same trigger event (first-ever real ship-release execution against production rel-830) and share the same class of root cause (preflight-side deadlocks that were latent until real merge-time was reached).

Historical context: 8.2.0 shipped 2026-07-08/09 via manual click-through — `ship-release.yml` was never invoked on it end-to-end. rel-820's earlier ship-release test dispatches (2026-07-22) all failed at earlier preflight gates (PR-shape, review-decision, mergeStateStatus) and returned before hitting the merge API, so the merge-time and merge-API-permission classes of gate were never exercised. rel-830's cut on 2026-08-12 was the first time a production Conductor PR reached the merge attempt through ship-release. The 8.3.0 ship on 2026-08-18 was the first time it succeeded end-to-end.

**Findings + fixes (in the order they surfaced during 8.3.0 ship attempts):**

1. **[#13570](https://github.com/openemr/openemr/pull/13570)** — Preflight enumerated every check in `statusCheckRollup` and blocked on any non-{SUCCESS, NEUTRAL, SKIPPED} conclusion; no bypass. `PHP 8.6 - Isolated Tests` (upstream PHP bug) failing alone would deadlock every release for weeks until PHP upstream fixed it. Added `ignore_checks` CSV workflow_dispatch input that threads through the orchestrator into `reasonsFromStatusRollup`, exact-match on `name`/`context`.

2. **[#13574](https://github.com/openemr/openemr/pull/13574)** — Even with #13570's ignore-list working, preflight still blocked on `mergeStateStatus=UNSTABLE (need CLEAN)`. GitHub reports UNSTABLE whenever a non-required check is failing, regardless of whether that check is on our ignore-list. Extended the mergeStateStatus rule: `UNSTABLE` passes when the rollup evaluation returned no blockers (i.e. every failing check was on the ignore-list). CLEAN + UNSTABLE-with-ignore now accept; DIRTY/BEHIND/HAS_HOOKS/UNKNOWN still hard-block.

3. **[#13581](https://github.com/openemr/openemr/pull/13581)** — `docker-validate-release-targets.yml` on the finalize PR failed because the proposed `openemr_version_ref: v8_3_0` row references a tag that doesn't exist yet — the conductor merge is what creates the tag. `check validate conclusion=FAILURE` + `check All Checks Passed conclusion=FAILURE` (which aggregates validate) blocked preflight for the finalize target. Made the validator finalize-PR-aware: on `release-finalize/*` PRs (three-way guard: branch prefix + head repo == this repo + opener == `openemr-release-bot[bot]` to block spoofing), ref-resolution 404s degrade from error to warning; master-row alignment stays strict.

4. **[#13582](https://github.com/openemr/openemr/pull/13582)** — Two issues in one PR: (a) `gh pr view --json statusCheckRollup` returns every re-run attempt on the head SHA, so a stale FAILURE from a pre-fix run kept blocking preflight even after a fresh green re-run — added dedupe by check name/context, latest-by-`completedAt`/`startedAt`/`createdAt` wins. (b) Docs + Finalize PRs are AUTO-drafted by their generator workflows and only auto-flipped by post-tag workflows; preflight blocking on their draft state deadlocked the ship (drafts don't flip until conductor merges, conductor won't merge until preflight passes). Added `$requireNonDraft` to `getReadiness`, defaults true; orchestrator passes false for Docs + Finalize (symmetric with `requireApproval`).

5. **[#13590](https://github.com/openemr/openemr/pull/13590)** — Preflight required `reviewDecision=APPROVED` on the Conductor, but GitHub only populates `reviewDecision` when branch protection has enabled pull-request-review requirements on the target rel branch. rel-830 has `required_pull_request_reviews=null`, so `reviewDecision` stayed null regardless of how many times an admin clicked APPROVE. Verified via GraphQL that reviews were present, current-head-scoped, and APPROVED state — but `reviewDecision` remained null. Retired the APPROVED requirement across all roles. Human-ready signal for Conductor is now `isDraft=false` alone (already required per gate 4's `requireNonDraft`). CHANGES_REQUESTED reviews still block. Plumbing kept intact for future opt-in per-role if branch-protection posture changes.

6. **[#13607](https://github.com/openemr/openemr/pull/13607)** — After all prior fixes landed and every settled-state signal came back clean via personal-token queries, ship-release STILL saw `mergeStateStatus=BLOCKED` on the same PR at the same head SHA that a human's UI session saw as UNSTABLE. GitHub computes `mergeStateStatus` per-token; App tokens are treated as service integrations and are more restrictive (likely interpret "no review completed" as blocking regardless of branch-protection config). Extended #13574's UNSTABLE conditional-accept to also cover BLOCKED, with stricter guard `mergeable=MERGEABLE` (UNSTABLE inherently implies mergeable; BLOCKED is broader so needs explicit check). DIRTY/BEHIND/HAS_HOOKS/UNKNOWN still hard-block.

7. **[#13619](https://github.com/openemr/openemr/pull/13619)** — Preflight finally cleared for semi-auto dispatch. Merge attempt returned `GraphQL: Resource not accessible by integration (mergePullRequest)`. GitHub's `mergePullRequest` mutation requires **`contents:write`**, not `pull-requests:write` (merging a PR technically writes to the base branch's content, even though the trigger is a PR action). The App installation had contents:write on both openemr and website-openemr; the workflow was scope-DOWNing the minted token to `contents:read`. One-line bump: `permission-contents: read` → `write`. Covers Conductor + Finalize + Docs merges (all three route through the same mutation; token scoped to both repos with the same permission set).

**Config-side gap (not a code fix, but part of the same ship-day story):**
- **Rel-branch ruleset bypass for the release App.** Between fixes #13590 and #13619, semi-auto's first live merge attempt failed with `Pull request ... is not mergeable: the base branch policy prohibits the merge`. rel-830's `Restrict updates` ruleset was scoped to admins + associate-admins + the auto-merge app; the release App wasn't in the bypass list. No code change fixes this — it's a per-rel-branch ruleset config an admin must add. Documented in `RELEASE_PROCESS.md`'s "escalate to human/org owner" section post-ship. Website-openemr's master ruleset may need the same treatment before full-auto Docs merge works; not verified yet.

**Also shipped as part of the ship-day batch (not preflight-deadlock but related):**
- **[#13589](https://github.com/openemr/openemr/pull/13589)** — Moved three SQL migrations (from #13374 `api_log.client_id`, #13490 `care_plan` engagement category, plus the leftover contents of the file) from `sql/8_2_0-to-8_3_0_upgrade.sql` to `sql/8_3_0-to-8_4_0_upgrade.sql` on master. Two migrations landed post-rel-830-cut but were file-targeted to the wrong upgrade file due to the file-rename-dance-leftover pattern documented in G32. Fixed the shipped-8.3.0 → 8.4.0 upgrade-path gap. rel-830 unaffected (features not intended for 8.3.0).
- **[#13586](https://github.com/openemr/openemr/pull/13586)** + **[#13587](https://github.com/openemr/openemr/pull/13587)** — Backports of `docker/fsupgrade` fix (#13583 by Stephen Waite, master-side) to rel-830 and rel-820. The docker fsupgrade scripts sed-patched `sql_upgrade.php` targeting a line that a code refactor had rewritten, silently no-ing out; upgrades replayed from 2.9.0 on every hop (~23 min instead of ~4). Backports needed on the 8.3.0 docker image before it built.

**Shared trigger (all nine findings):** the 8.3.0 ship day was the first time ship-release-and-downstream ran end-to-end against a real production rel branch. All nine findings surfaced because that ship-day exercised code paths + config surfaces + downstream infrastructure that no prior dispatch or dry-run had reached.

**Root causes (grouped by finding class):**

- **Preflight-deadlock root cause (applies to the six preflight code fixes #13570 / #13574 / #13581 / #13582 / #13590 / #13607).** Ship-release preflight was designed against a mental model of "a human admin does the merge from the UI." Every preflight gate that surfaced (mergeStateStatus semantics per-token, reviewDecision null when branch protection doesn't require reviews, rollup dedup for stale re-runs, downstream draft tolerance, finalize-PR-aware validator, ignore-list for upstream-known-broken jobs) reflected an assumption about App-vs-human context that only got tested when a real ship's preflight had to evaluate a real production PR state. Prior test dispatches all hit blockers at these same gates but the blockers were removed by admin action (undraft, approve, etc.) rather than by loosening the code; the code stayed strict until a real ship exposed the design deadlocks.
- **Merge-API permission root cause (applies to #13619).** After all six preflight fixes cleared, semi-auto's first live merge attempt returned `GraphQL: Resource not accessible by integration (mergePullRequest)`. GitHub's `mergePullRequest` mutation requires `contents:write` (merging writes to base branch content), not `pull-requests:write` (which only covers PR-lifecycle actions — open, close, comment, review). The ship-release workflow's token-scope-down was requesting `permission-contents: read` at mint time, so the ephemeral token literally couldn't merge regardless of the underlying App installation permissions. This is a merge-path permission gap, distinct from preflight — preflight had already succeeded when the mutation failed. Not preflight-deadlock: preflight-then-merge-permission-fail. Every prior ship-release test dispatch failed at earlier preflight gates and returned before reaching squashMerge, so this bug hid behind the six preflight fixes above.
- **Configuration gap root cause (applies to the ruleset-bypass config change).** Rel-branch "Restrict updates" ruleset was scoped to admins + associate-admins + specific auto-merge apps. The release App wasn't in the bypass list. Not a code issue — a per-rel-branch admin config an operator has to apply proactively at cut time. Documented in `RELEASE_PROCESS.md`'s escalate-to-human section post-ship.
- **Migration-cleanup root cause (applies to #13589 SQL file moves).** Post-cut PRs #13490 + #13374 landed schema work into `sql/8_2_0-to-8_3_0_upgrade.sql` on master — the leftover-populated file after rel-830 cut. See G32 for the file-rename-dance + no-review-time-signal root cause. #13589 was a same-day cleanup of the misfile, not a preflight-related fix.
- **Docker upgrade root cause (applies to #13586 + #13587 backports).** Stephen Waite's #13583 fixed the docker fsupgrade sed pattern on master (sed targeted a `sql_upgrade.php` line that had been refactored away → silent no-op → upgrades replayed from 2.9.0 on every hop). Backports to rel-830 + rel-820 were needed before the 8.3.0 docker image built with the fix. Same shape as any per-release docker-side backport — not preflight-related.

**Systemic lesson:** every real ship-release execution is an integration event that exercises multiple GitHub API surfaces + token-permission behaviors + branch-protection interactions not covered by dispatch tests that fail earlier. The `release-mechanism-smoketest.yml` covers `openemr:release-prep` against a shipped tag but not the ship-release merge-API path (which needs a live PR + live merge to exercise). Adding a periodic smoke-test dispatch of ship-release against a throwaway PR would catch this bug class at land time; deferred as follow-up. In the meantime, treat every first real ship after significant ship-release-code churn as a cascade-discovery event similar to G31 for cuts.

**Also surfaced (deferred):** cosmetic gap in the forum announcement post — the `openemr_email_logo.png` referenced by `forum.md.twig` is designed to sit on the OpenEMR-blue `#00509d` email header block; it's white-on-transparent artwork that renders invisible against Discourse's default light theme. Additionally `|500x0` in the Discourse dimension syntax collapsed the image render box to zero height regardless of artwork. Durable fix: pre-composite an `openemr_forum_logo.png` (blue-background, padded) as a website asset on open-emr.org, update `forum.md.twig` to reference it. For 8.3.0 today the paster manually swapped in a `weserv.nl`-proxied composited variant; template still holds the broken reference for future releases.

### G34 — rel-840 cut surfaced Docker Upgrade Process test recreate bug  *(discovered 2026-09-10, all SHIPPED 2026-09-10)*

**STATUS: SHIPPED 2026-09-10** as a false-start + revert + correct-fix cascade of 4 PRs same day. Consolidated here because the findings share a single trigger event (first branch-cut PR CI to exercise the `docker/container_benchmarking/` upgrade test's post-#13614 recreate shape) and one shared root cause (writable-layer wipe on recreate breaks the check_upgrade guard when `/root/docker-version` is ahead of the git-cloned code copy).

Historical context: rel-830 cut on 2026-08-12 with a passing Container Functionality release check because the upgrade test at that time used `docker-compose restart` — the writable layer survived, so openemr.sh's setup-time writeback of `${OE_ROOT}/docker-version = /root/docker-version` value carried across into the check_upgrade evaluation and the guard passed. openemr/openemr#13614 (Stephen Waite, merged 2026-08-25) changed the test's Step 3 from `restart` to `stop + rm + up` (recreate) so the test would exercise the real production-upgrade shape (new image → new container → setup-removed files like `sql_upgrade.php` are restored from the image). That change was validated against master's daily CI shape where `/root/docker-version` == the code copy from the start, so the guard never depended on the writeback and the change looked green. rel-840 was the first branch-cut PR CI to run against the post-#13614 test — 16 days after #13614 landed.

**Findings + fixes (in the order they surfaced during rel-840 cut):**

1. **Broken test on branch-cut PRs.** Both branch-cut PRs (openemr/openemr#13924 rel-side and openemr/openemr#13926 master-side) failed the Container Functionality release check with `FAIL: Docker Upgrade Process - Upgrade started: 0`. Diagnosis: the built branch-cut PR image has `/root/docker-version = N` (14, from PR's Dockerfile `COPY docker/release/upgrade/docker-version`) but `${OE_ROOT}/docker-version = N-1` (13, from the Dockerfile's git clone which snapshots the target branch's pre-PR state). On Step 1 (fresh install), openemr.sh's setup writeback (openemr.sh lines 992-995) syncs `${OE_ROOT}/docker-version` and `${OE_ROOT}/sites/default/docker-version` to `/root/`'s 14 in the writable layer + upgrade_sites volume. Step 2 sets sites=1 to stage the upgrade trigger. Step 3's recreate (post-#13614) wipes the writable layer, so `${OE_ROOT}/docker-version` reverts to the git-cloned 13 while sites=1 survives on the volume. Recreate-boot check_upgrade sees `root=14, code=13, sites=1`; the guard requires `root == code AND root > sites`, first clause fails, no upgrade fires, test asserts `Upgrade started: 0`. Not a production bug — production images always have `root == code` (both baked from the same build) — but exposed on every future branch-cut PR until fixed.

2. **False-start fix (openemr/openemr#13928 master + openemr/openemr#13929 rel-840, MERGED then REVERTED).** First fix attempt bind-mounted a host-side `code-version-override` file over `${OE_ROOT}/docker-version` with `/root/`'s value, active from Step 1 of the test. That pinned the code copy across the recreate wipe, satisfying the guard on the recreate boot. But it also active from Step 1's initial `docker-compose up`, so on the fresh-install boot check_upgrade saw `root=14, code=14 (from pin), sites=13 (git-cloned to fresh volume)` — the guard passed and `run_upgrade` fired before openemr was configured. openemr.sh's run_upgrade exited with `Error: Cannot upgrade - OpenEMR is not configured yet`, leaving the container unhealthy. Result: Docker Upgrade Process test now failed at Step 1 on **every** PR touching `docker/release/**` or `docker/container_benchmarking/**` — regression scope wider than the branch-cut-only original bug the fix targeted.

3. **Correct fix (openemr/openemr#13934 master + openemr/openemr#13935 rel-840, MERGED).** Reverted #13928/#13929 and reapplied the bind-mount scoped to Step 3's recreate only. Between Step 2 and Step 3, the test writes a `docker-compose.recreate.yml` override file with only the bind-mount volume, and Step 3's `up` command merges it via a second `-f`. Step 1's initial fresh install uses the base compose file only, so setup completes normally. The recreate then pins `${OE_ROOT}/docker-version = /root/`'s value across the writable-layer wipe, and check_upgrade fires as intended: `root=14, code=14 (from bind-mount), sites=1 (test-staged)` → guard passes → upgrade runs → sites advances 1→14. Verified on both master and rel-840 sides + on the previously-failing branch-cut PRs after their close/reopen re-triggered CI against the merged fix.

**Also observed (GitHub Actions gotcha, not a code fix):** GitHub's `refs/pull/N/merge` ref is recomputed asynchronously after base-branch pushes. When the fix PRs merged to master/rel-840 and the branch-cut PRs were closed/reopened seconds later to force fresh CI, the reopens fired against a stale `merge_commit_sha` frozen in the `pull_request.reopened` event payload — actions/checkout fetched the pre-fix merge SHA and the test failed again (same symptom pre-fix). A second close/reopen ~15 minutes later fetched the correct fresh merge (parent = current base tip = fix merge) and the test passed. Practical rule: after a base-branch push affecting a PR's merge, wait a few minutes before triggering PR CI re-runs so GitHub's merge-ref cache catches up. No code fix — a GitHub-side quirk to remember.

**Root causes:**
- **#13614 landed the restart→recreate change** with validation limited to master's daily CI (where `root == code` from image build, so the writeback wasn't load-bearing for the guard). The branch-cut-PR test scenario — where PR's Dockerfile COPY bumps `/root/` ahead of what the git clone will find in the source tree — was not exercised by anything between 2026-08-25 and rel-840 cut. Only branch-cut PRs create this mismatch; only branch-cut PRs would surface the bug.
- **Coverage gap.** `docker/container_benchmarking/test_suite.sh` runs only in the Container Functionality workflow, which fires on PRs touching `docker/release/**` or `docker/container_benchmarking/**`. Neither `release-mechanism-smoketest.yml` nor `acceptance-docker.yml` exercises this test path. Daily-master CI runs it, but daily-master has no `/root/` vs code drift (same-build invariant), so the specific test scenario the recreate change broke was never a daily-CI concern.
- **False-start-fix root cause.** The first fix's designer (me, this session) reasoned about the Step 3 recreate boot in isolation and missed that the Step 1 fresh-install boot also runs check_upgrade — with the bind-mount active from Step 1, the fresh-boot check_upgrade fires prematurely. Correct fix required scoping the override to the recreate step only, which needed the two-compose (`-f` merge) mechanism.

**Systemic lesson:** every rel-branch cut is an integration event that exercises workflow shapes not routinely covered — G31 covered branch-cut-automation, byte-identical, and release-prep conductor surfaces. G34 adds the `docker/container_benchmarking/` test surface to the list. The specific pattern (a change to a test's core mechanism validated only against the daily-CI shape, then breaking a distinct PR-time shape that fires only on branch-cut PRs weeks later) recurs: **any change to `docker/container_benchmarking/test_suite.sh`'s Step 3 mechanism should be validated against a synthetic branch-cut-PR scenario before landing**, e.g. by manually bumping `docker/release/upgrade/docker-version` in the same PR to simulate the `/root/` vs code drift. Not automatable without infrastructure (which would essentially rebuild what branch-cut-PR CI already does after the fact); realistic mitigation is a comment in test_suite.sh calling out the invariant and any future test-mechanism changer to think through it. Also worth noting: medium-term the release image build is planned to migrate to a package-style source (respects `.gitattributes`), at which point the `/root/` vs code drift no longer exists — the bind-mount override in #13934/#13935 becomes a no-op that can be removed then.

### G35 — First ship of 8.4.0 surfaced 3 latent acceptance-recovery bugs in cascade  *(discovered 2026-09-13, all SHIPPED 2026-09-13)*

**STATUS: SHIPPED 2026-09-13** as a root-cause fix + two blocker hotfixes exposed during recovery, all same-day. Ship completed via bypass path after the recovery workflow itself had to be repaired mid-ship. Consolidated here because all three findings share the same trigger event (first attempt to publish 8.4.0 hit an acceptance-gate false-negative, and each recovery attempt exposed the next-latent bug in the recovery path).

Historical context: 8.3.0 shipped 2026-08-18 via a straight-through `ship-release.yml` + `build-release-on-tag.yml` path — acceptance-gate passed on first try, no recovery path invoked. 8.4.0 was the first ship where an acceptance-gate failure forced use of the `acceptance-only.yml` recovery workflow. Before this event nobody had exercised that workflow end-to-end since its Phase 10e-2 refactor on 2026-07-30 (openemr/openemr#13294), so multiple latent bugs surfaced in cascade as each fix uncovered the next.

**Findings + fixes (in the order they surfaced during 8.4.0 recovery):**

1. **Root cause: `ACCEPTANCE_EXPECTED_VERSION` mismatch (openemr/openemr#13974).** `ship-release.yml` merged the Conductor and created the `v8_4_0` tag. `build-release-on-tag.yml` fired with inherited `github.ref=master`, called `acceptance-package.yml` via `workflow_call`, whose `detect-mode` step's `actions/checkout` landed on master — carrying `version.php` = `8.5.0-dev`. `detect-acceptance-mode.sh` line 421 (workflow_call gate branch) passed `build_locally=true` to `emit_expected_version`, which reads the checkout's `version.php` — stripped to `8.5.0`. Every acceptance-gate cell then failed with `expected='8.5.0' actual='8.4.0'` because the tarball was built with `--release-version=8.4.0` and self-reports 8.4.0 verbatim. Fix: `emit_expected_version("false")` in the workflow_call gate branch so `expected_version = LAST_RESOLVED_TO_VERSION = to_version = 8.4.0`. Introduced by openemr/openemr#13761 (2026-09-01, "decouple version-assertion source from TO_VERSION label"); 8.4.0 was the first ship after that change (~13-day latency).

2. **Recovery-path bug 1: `acceptance-only.yml` missing `actions/checkout` (openemr/openemr#13972).** With the artifact functionally validated (only version-display + shell DB-version assertions failed against the bogus expected — all fresh-install / upgrade / wizard groups passed), the plan was to use `acceptance-only.yml`'s `skip_acceptance=true` escape hatch (RELEASE_PROCESS.md action 6) to skip the flaky assertion and publish directly. First dispatch died at exit 127: `.github/scripts/validate-source-run.sh: No such file or directory`. Diagnosis: the `fetch-source-artifact` job called scripts under `.github/scripts/` without first running `actions/checkout`, so the workspace was empty at script-invocation time. Same bug on the `docker-acceptance-only.yml` sibling. Introduced by openemr/openemr#13294 (Phase 10e-2 extract of the inline validation to shared scripts, 2026-07-30) — actionlint doesn't cross-reference script existence against checkout presence, and neither workflow had been exercised end-to-end since the refactor. Fix: add `- uses: actions/checkout@v7` as the first step of both jobs.

3. **Recovery-path bug 2: `EXPECTED_WORKFLOW_PATH` single-value hardcoding (openemr/openemr#13973).** After #13972 unblocked the checkout, the next dispatch died at `validate-source-run.sh`'s workflow-path check: `source run ... was produced by '.github/workflows/build-release-on-tag.yml', not '.github/workflows/build-release.yml'`. `acceptance-only.yml` hardcoded `EXPECTED_WORKFLOW_PATH=.github/workflows/build-release.yml` (the manual workflow_dispatch flow), but `ship-release.yml` goes through `build-release-on-tag.yml` (auto-fires on tag creation). Both produce the same `openemr-release-candidate-<version>` artifact shape, but the exact-string check rejected the on-tag variant — tag-triggered ship failures had no recovery path. Fix: change `EXPECTED_WORKFLOW_PATH`'s contract from a single path to a comma-separated list; `acceptance-only.yml` now accepts both dispatch + on-tag variants. Backward compatible for single-path callers (docker sibling stays single-path).

**Regression tests added (openemr/openemr#13974, same PR as the root-cause fix):**
- **detect-acceptance-mode BATS** — updated the "workflow_call gate happy path" test to assert `expected_version=to_version` (not `expected_version=<version.php value>`) with an explicit negation check; added a new test simulating the exact 8.4.0 shape (checkout on master with `version.php=8.5.0-dev` while `DISPATCH_TO_VERSION=8.4.0` → asserts `expected_version=8.4.0`).
- **validate-source-run BATS** — 3 new tests for the multi-path `EXPECTED_WORKFLOW_PATH` shape (accepts first path, accepts second path with the specific 8.4.0 ship regression guard, rejects paths not in list with clear error).
- **New `.github/scripts/lint-workflow-checkout-needed.py` + pre-commit hook** — catches the openemr/openemr#13972 class of bug generically. Scans every workflow YAML for jobs whose steps reference `.github/scripts/`, flags any that lack `actions/checkout` in the same job. Would have caught #13972 at commit time.

**Also observed (deferred / GitHub-side, not code fixes):**
- **`release-amendment.yml` peter-evans timing out reading GitHub's API response after successful PR create/update.** Amendment workflow failed twice in a row at the rel-side peter-evans step (each attempt actually succeeded server-side — PR #13975 was created + updated correctly — but peter-evans's response-read timed out and returned failure). Third rerun succeeded end-to-end. Consistent with the general GitHub-side latency window during this ship. No code fix; if this recurs consistently, options are (a) adding `continue-on-error: true` on the rel-side step so master-side + release-body steps run regardless, or (b) manual completion of the missing pieces.
- **Docker Hub 502 Bad Gateway on `docker buildx imagetools create`.** master's Docker build release run failed at publish with `received unexpected HTTP status: 502 Bad Gateway`. rel-840's publish (the load-bearing one shipping `latest`) succeeded 90 seconds later. Recovery: `gh run rerun --failed <run-id>` when Docker Hub calms down.
- **`refs/pull/N/merge` cache lag after base-branch pushes.** Same pattern as G34's related-observation note — when a rel-branch push and a PR close/reopen fire close together, actions/checkout on the reopen may still fetch a stale merge SHA. Bit us again during the initial acceptance-only.yml debug cycle before we understood the pattern.
- **`site` workflow `startup_failure` on the initial merge of website-openemr#218 (release-docs: 8.4.0)** with no runtime error — pure GitHub Actions infrastructure hiccup. Rerun cleared it. release-docs-ci had the same shape but its rerun API returned HTTP 500 on the first attempt; second attempt took.

**Root causes:**
- **#13761 root cause.** The `emit_expected_version(build_locally)` function's `build_locally` parameter has a distinct meaning from the workflow_call gate's `build_locally=true` short-circuit — one means "read version.php from checkout (auto-fire path where to_version is cosmetic 99.99.99)", the other means "skip the git-diff dance; caller already has the tarball". The workflow_call gate branch incorrectly passed `"true"` to `emit_expected_version`, conflating the two.
- **#13294 root cause.** Extracted inline validation into shared scripts + BATS-tested the scripts thoroughly, but the workflows calling those scripts weren't re-verified for the workspace-availability precondition. actionlint validates workflow syntax but doesn't cross-reference script existence against checkout presence — a class of workflow-shape invariant that no existing lint enforced. Added `lint-workflow-checkout-needed.py` in the same fix batch to close that gap.
- **`EXPECTED_WORKFLOW_PATH` single-value assumption.** `acceptance-only.yml` was designed for the workflow_dispatch flow (manual re-run of a specific build-release.yml run), not the tag-triggered flow that ship-release uses in production. Both produce the same artifact shape — but the recovery-path validator didn't know that. Not a "bug" from the recovery-path author's perspective (they built for the intended use case) — surfaced only when the recovery path was first invoked from the tag-triggered pipeline.

**Systemic lesson:** every recovery-workflow path is itself first-exercised on the ship where it's needed. Neither `acceptance-only.yml` nor `docker-acceptance-only.yml` had been dispatched end-to-end between the Phase 10e-2 refactor (2026-07-30) and this 8.4.0 ship — so the two blocker hotfixes (#13972 missing checkout, #13973 single-path hardcoding) surfaced together with the root-cause bug they were needed to work around. Pattern extends G31 / G33 / G34: **any code path that fires only in "the release didn't go smoothly" scenarios should be periodically exercised outside a real ship to keep it warm.** Followup addressed 2026-09-15 for both surfaces — see [G36](#g36--recovery-path-smoketest-proactive-warm-up-of-the-recovery-workflow-chain--shipped-2026-09-15) for the full design; the tarball-side implementation is described in the initial G36 entry and the docker-side sibling (parallel `smoketest-docker` job that dispatches `docker-build-release.yml --dry_run` for a preserved-candidate source, then chains into `docker-acceptance-only.yml`) is documented in G36's "Docker sibling smoketest (SHIPPED 2026-09-15)" subsection.

### G36 — Recovery-path smoketest: proactive warm-up of the recovery-workflow chain  *(SHIPPED 2026-09-15)*

**STATUS: SHIPPED 2026-09-15** as a nightly `.github/workflows/recovery-path-smoketest.yml` workflow. Directly addresses [G35](#g35--first-ship-of-840-surfaced-3-latent-acceptance-recovery-bugs-in-cascade--discovered-2026-09-13-all-shipped-2026-09-13)'s systemic lesson: the acceptance-only recovery chain is only ever invoked during real ship-day failures, so any refactor that lands between ships surfaces at the next ship that needs it. This smoketest keeps the chain warm on a nightly cadence, catching regressions before they hurt a real ship.

**Design:**

- **Nightly cron at 02:00 UTC** (outside typical release-mechanism activity windows), plus `workflow_dispatch` for on-demand verification after landing recovery-workflow refactors. Master-only per its own `if:` guard.
- **Chained-fresh-source pattern.** Each smoketest run:
  1. Picks the current-shipped rel-line + tag from `.github/release-targets.yml` (the row whose `docker_tags` contains `latest`). Same source-of-truth `docker-release-orchestrator.yml` uses for deciding which image to tag as `latest`, so the picker returns the current shipped release by definition.
  2. Dispatches `build-release.yml` with `dry_run=true` + the picked tag as `version_branch`. Checkout resolves the ref → source is exactly the shipped commit → downstream steps (CHANGELOG extract, package assemble, acceptance version-display) all line up without stubs or bypasses. Bonus: exercises `build-release.yml` itself, previously in the same "first-run-on-real-ship" category as the recovery workflows.
  3. Dispatches `acceptance-only.yml` twice, both with `no_publish=true`:
     - **Variant A** — `skip_acceptance=true`. Exercises the actual G35 recovery pattern (source's acceptance already passed; just redo publish). Runs first as fail-fast on any skip-acceptance routing bug (~few min).
     - **Variant B** — no `skip_acceptance`. Full acceptance matrix + confirms `no_publish` gate blocks publish AFTER a green acceptance. The more common recovery pattern. Slow (~30-40 min).
  4. Runs the guardrail-verify step (see below).

**Four-layer guardrail model against stomping a real release:**

1. **Per-dispatch, hardcoded in smoketest:** `dry_run=true` on build-release, `no_publish=true` on both acceptance-only variants, `skip_milestone_check`/`skip_ghsa_check` on build-release (preflight isn't gated on `!dry_run`, and a shipped-version milestone/GHSA re-check would gate the smoketest on unrelated ongoing security-workflow state).
2. **Pre-dispatch preconditions:** picker's chosen tag MUST already exist on origin; GitHub Release for that tag MUST already exist. Abort the entire smoketest before any dispatch if either fails.
3. **Server-side rejection (external, not workflow-controlled):** `git push tag <existing>` rejects; `gh release create <existing>` returns 422.
4. **Runtime post-verification.** Snapshot the tag SHA + a sha256 hash of the Release's editable-fields payload (body, name, isDraft, isPrerelease, targetCommitish, publishedAt, createdAt, assets) BEFORE any dispatch. After all dispatches (with `if: always()` so this fires even on earlier failure), re-check and hard-fail with `GUARDRAIL FAILED` if either drifted.

For a real release to be stomped, ALL FOUR layers would need to fail simultaneously.

**Cascade of PRs that shipped this:**

- **openemr/openemr#13985** — `no_publish` mode on `acceptance-only.yml` + `docker-acceptance-only.yml`. G35's proposed followup identified that `skip_acceptance=true` alone doesn't prevent publish — the publish job still ran when source validation succeeded, so a naive smoketest would create/overwrite real Release assets. #13985 added a required `no_publish=true` input (with mandatory audit-trail reason) that gates the publish job at the recovery-workflow layer. Prerequisite for the smoketest itself.
- **openemr/openemr#13991** — the initial `recovery-path-smoketest.yml` workflow (synthetic `99.YYYYMMDD.HHMMSS` version marker + iterate-rel-branches picker + snapshot-before-retry marker checks).
- **openemr/openemr#14010** + **openemr/openemr#14014** — CHANGELOG-stub band-aids for the synthetic marker. Later reverted (see below). Design decision documented at the time was to use the synthetic marker as belt-and-suspenders against any hypothetical `dry_run`-gating regression.
- **openemr/openemr#14017** — pivot from synthetic marker to current-shipped version. First real-use surfaced a cascade of divergences from what the rel-branch source actually reports (CHANGELOG absent, package-assembler dirty check, acceptance version-display mismatch). Each divergence required a bespoke bypass — and each bypass was a new code path that could itself regress and let the smoketest silently miss real issues (the opposite of the smoketest's purpose). Traded the synthetic-marker isolation for the safety-gate + runtime-verify guardrails above. Also switched the picker to read the `latest`-marked row in `release-targets.yml` (single source of truth aligned with `docker-release-orchestrator.yml`), extracted the picker to `.github/scripts/pick-smoketest-target.sh` with 17 BATS tests, added the L4 runtime guardrail verify, and reverted the vestigial 99.x CHANGELOG-stub step from #14010/#14014.
- **openemr/openemr#14018** — `derive_from_version` filter exclude-to_version. First smoketest run with real 8.4.0 source found variant B's upgrade / wizard-upgrade cells degenerating to "upgrade 8.4.0 -> 8.4.0" no-op because `detect-acceptance-mode.sh`'s `derive_from_version` had a latent bug: when TO happened to be in the shipped manifest (the smoketest-against-shipped case), it returned TO as the max — degenerate. Real ships never hit this because the target version isn't in the manifest yet at acceptance time. Fix: filter out `LAST_RESOLVED_TO_VERSION` after the shipped-manifest intersection. Also benefits any future real-recovery-of-already-shipped-version scenario. 3 new BATS tests.

**First fully-green end-to-end smoketest run:** 34952720263 (2026-09-15).

**Design decisions worth remembering:**

- **Real-version over synthetic-version.** After the initial 99.x approach caused three cascading downstream divergences (CHANGELOG absent, dirty checkout guard, version-display mismatch), the real-version approach with L2 + L4 guardrails was simpler AND safer AND semantically clearer. The synthetic-marker approach was theoretically safer against hypothetical gating regressions but was buying less protection than expected — each bypass was a new code path that could itself regress. Layer 4's runtime hash-verify covers the actual stomp concern cleanly.
- **Build source is the tag's commit, not the rel-branch tip.** Passing `version_branch=<tag>` (not `version_branch=rel-XYZ`) to `build-release.yml` means checkout resolves to the exact shipped commit. Handles two edge cases with no special-case logic: fresh rel cut whose version hasn't shipped yet (the `latest` marker in `release-targets.yml` stays on the previous rel-line until the new version ships), and post-release version bump on the rel branch (checkout uses the tag's commit, not the drifted rel-tip).
- **Picker reads `release-targets.yml`'s `latest` row directly.** Not "iterate git tags on that line" — because a git tag can exist without a corresponding Release, and the "latest" marker in `release-targets.yml` is by definition the currently-shipped release (`docker-release-orchestrator.yml` uses this same file to decide which image gets `latest`; if a row is marked `latest`, it IS the current shipped release). Simple + single-source-of-truth.
- **Snapshot before dispatch for build-release lookup.** `SHIPPED_VERSION=8.4.0` is a stable value in the display title, so prior nightly runs + real ship dispatches share the same marker. Snapshot matching run IDs before dispatch → filter locate + pre-retry to "matches version AND not in baseline" = definitely our new run. Acceptance-only lookups use a different technique: the run-name template embeds `source_run_id` which IS unique per smoketest (each dispatches a fresh build-release), so filter on `contains("(source run ${SOURCE_RUN_ID})")` is unambiguous without baseline.

**Noise-handling policy:**

- **One red in isolation is NOT action.** Transient GitHub API 5xx (e.g. HTTP 500 on `POST /actions/workflows/.../dispatches` — observed in run 34952209883) and Docker Hub 502 flakes exist. Single-retry patterns on dispatch calls tolerate most; when they don't, one red night is data, not signal.
- **Two-plus reds on consecutive nights from the same failure class = investigate + likely file / promote to a G-entry.** This is where the smoketest earns its keep — catching the real regressions before they hurt the next ship.

**Docker sibling smoketest (SHIPPED 2026-09-15):**

Added as the `smoketest-docker` job parallel to the tarball `smoketest` job in `.github/workflows/recovery-path-smoketest.yml`. Extends the recovery-path warm-up coverage from tarball (`acceptance-only.yml`) to docker (`docker-acceptance-only.yml`) — same G35 systemic-lesson motivation, same L1/L2/L4 guardrail model with two docker-specific differences.

**Design iteration:** an initial attempt (openemr/openemr#14035) tried to reuse the last successful nightly `docker-build-release` run as source, avoiding a docker-side `dry_run` mode. That first PR shipped and was immediately reverted when manual verification failed — the reuse approach hit `docker-acceptance-only.yml`'s `verify-dockerhub-tag-exists` guardrail: `docker-build-release`'s successful publish path deletes the candidate tag as part of the `cleanup-candidate` job, so every successful nightly run has already cleaned up its candidate. No preserved candidate = no source for the smoketest. The redesign (this PR, openemr/openemr#TBD) added a proper `dry_run` mode to `docker-build-release.yml` that skips both `acceptance-gate` + `publish-and-cleanup` so the candidate stays, and the smoketest dispatches docker-build-release fresh with that mode — directly analogous to how the tarball job dispatches `build-release.yml --dry_run` for its source.

**Design:**

- **Fresh docker-build-release dispatch per smoketest run.** `dry_run=true + gate_with_acceptance=true` produces a candidate on Docker Hub (via merge-manifest's multi-arch imagetools create) then SKIPS acceptance-gate + publish-and-cleanup. Candidate stays available for docker-acceptance-only to consume. `docker_tags` is set to a globally-unique `smoketest-canary-<runid>-<timestamp>` value so any accidental publish (in case dry_run gating regresses) would push the canary rather than clobber real tags. Same snapshot-before-dispatch pattern as tarball for run-ID capture.

- **Two variants (mirrors tarball):** variant A (`skip_acceptance=true + no_publish=true`) fast fail-fast on skip-acceptance routing; variant B (`no_publish=true` only) full docker acceptance matrix.

- **L3 does NOT exist for docker.** Docker Hub accepts arbitrary re-push (unlike git tag / GitHub Release which server-side reject "already exists"). L4 is therefore more load-bearing here. Two signals used instead of the tarball's digest-baseline approach:

  - **L4a (publish-job-status check):** assert the `publish` job in each dispatched `docker-acceptance-only` run has conclusion=`skipped` (proving the `if: inputs.no_publish != true` gate held). Direct signal on the gate we're relying on, immune to Docker Hub state churn.
  - **L4b (canary-tag-absent check):** query Docker Hub for the canary tag post-run; if it exists, publish leaked → hard FAIL. Deterministic + no orchestrator race (canary name is unique per smoketest run, cannot collide with real orchestrator activity on `8.4.0` / `latest`).

  Digest-baseline was rejected because the nightly orchestrator LEGITIMATELY re-pushes `8.4.0` + `latest` every day (fresh Alpine base, dep updates), so baseline-vs-verify comparison would false-positive on orchestrator overlap. The canary approach sidesteps the race entirely.

**docker-build-release.yml `dry_run` gating:**
- `acceptance-gate`: `if: inputs.gate_with_acceptance && !inputs.dry_run` — skip so smoketest can run docker-acceptance-only itself (avoids duplicating ~40 min of matrix work)
- `publish-and-cleanup`: same gating — skip so the candidate stays on Docker Hub for downstream consumption
- Validation step at top of `prep` job: `dry_run=true` without `gate_with_acceptance=true` fails loudly (non-gated path publishes directly, no candidate produced)

**Cleanup step:** unconditional delete-if-present of BOTH the candidate tag AND the canary tag from Docker Hub via `.github/scripts/dockerhub-delete-tag.sh` (same script the docker publish path's cleanup-candidate job uses). Runs with `if: always()` so even a mid-run failure hits cleanup. Rationale:

- **Candidate tag (`release-candidate-<runid>-<attempt>`)** — the dispatched dry-run docker-build-release DID push this to Docker Hub as its handoff point between merge-manifest and (skipped) publish/cleanup. Under normal ship flow, publish-and-cleanup's cleanup-candidate step would delete it on green publish — but the smoketest sets `no_publish=true` which skips publish-and-cleanup entirely. So the smoketest takes over that cleanup responsibility.
- **Canary tag (`smoketest-canary-<runid>-<timestamp>`)** — should never have been pushed (publish gated off by no_publish), so the delete is a defensive no-op on green runs; on a red run from L4b (canary was found on Docker Hub, indicating the no_publish gate silently regressed) this deletes the stray.

Each delete's non-zero status is downgraded to a warning rather than hard-failing the smoketest — a Docker Hub cleanup API flake shouldn't red-flag an otherwise green recovery-workflow validation.

**Bonus: L4a also added to the tarball job** for consistency (belt-and-suspenders — the existing "state unchanged" hash-based check plus this direct publish-job-status assertion).

Cascade of PRs that shipped the docker sibling: openemr/openemr#14035 (initial attempt, reverted in same PR chain), openemr/openemr#TBD (this PR — revert + `dry_run` mode + re-add smoketest job).

**Followup opportunities (deferred):**

- **First observed regression → promote noise-handling policy to a G-entry.** The current policy is documented in the workflow header + this gap entry, but if we ever hit the "two consecutive same-class reds" trigger, that investigation deserves its own gap entry with the specific regression + fix.
- **Retire the "hardcoded 8.2.0 fallback" in `detect-acceptance-mode.sh`.** #14018's `derive_from_version` filter incidentally fixed the degenerate case for that fallback path (the fallback would previously have returned `from=8.2.0`= `to=8.2.0`). Fallback is likely vestigial in practice (no known caller hits it), but removing it or replacing with a loud error would be cleaner than leaving both the fallback and the degeneracy-fix in place.

### G37 — Audit of G36 smoketest scripts caught 2 latent bugs + 1 design gap  *(SHIPPED 2026-09-16)*

**STATUS: SHIPPED 2026-09-16** across two PRs (openemr/openemr#14045 refactor + BATS extraction that surfaced the bugs during CodeRabbit review; follow-up PR for the reusable caller-must-gate contract + preflight validation). All findings were caught by static audit rather than by a failing nightly run — this entry documents the pattern for future reference: "first-green nightly run" is not the same as "audit-clean" and both are worth doing.

**Trigger event:** refactor of `.github/workflows/recovery-path-smoketest.yml`'s inline safety-gate + baseline-capture + guardrail-verify bash blocks into three shared scripts under `.github/scripts/` (`assert-release-shipped.sh`, `recovery-smoketest-baseline.sh`, `recovery-smoketest-verify.sh`) with 36 total BATS tests. The refactor was pure code-organization + testability, but writing the tests + running them against the same mock payloads the CI reviewer exercised revealed the two latent bugs; the third finding was a design observation surfaced during a defense-in-depth audit of the surrounding workflow guards.

**Findings + fixes:**

1. **`set -euo pipefail` masked mapped exit codes in baseline + verify scripts.** Both scripts used `x=$(cmd | filter | filter)` capture assignments (`git ls-remote | awk`, `gh release view --jq '@json' | sha256sum | awk`, `gh run view --jq ... | head -1`). Under `set -euo pipefail`, a nonzero exit from `cmd` propagates through the pipeline and terminates the whole assignment BEFORE any custom error-handling branch can differentiate exit codes.

   - **In baseline.sh:** the script's documented contract was "exit 2 on git failure, exit 3 on gh failure." A real git or gh failure would instead terminate at the assignment with the pipeline's exit code and lose the diagnostic.
   - **In verify.sh:** worse impact — the script's documented contract was "aggregate all failures via FAILED=1 sentinel, then exit 2 at end." An early set-e termination skipped the sentinel AND all later checks AND the exit-2 aggregate. Callers `if: always()` still ran verify but verify's own internal aggregation was silently broken.

   **Fix:** wrap each capture in `if ! output=$(...); then ...; fi`. In baseline, that branch emits the mapped diagnostic + exit code. In verify, that branch sets a sentinel value + `FAILED=1` and continues so subsequent checks still run. Also swapped `| head -1` for jq `[...] | first // empty` to eliminate SIGPIPE risk under pipefail. All three code paths (`git ls-remote`, `gh release view` for hash, `gh run view` for publish-status) now guarded consistently.

2. **`downloadCount` in Release-hash caused L4a false-positive on every run.** `gh release view --json ... assets` returns each asset with `downloadCount` (CLI field name; REST API name is `download_count`) which increments on every asset download. The smoketest itself downloads the tarball as part of install-check → downloadCount bumps → sha256 of the emitted JSON differs from baseline → L4a "release state unchanged" check would false-positive.

   **Fix:** strip `downloadCount` from each asset via `--jq '.assets |= map(del(.downloadCount))'` in BOTH baseline capture and verify comparison so the projection is identical on both sides. All other asset fields (`name`, `size`, `digest`, `contentType`, `url`, etc.) retained — those only change via `gh release upload --clobber`, which is the mutation the guardrail defends against. Regression test proves downloadCount-only changes don't alter the hash, and a companion sanity test proves an asset-digest change still DOES alter it.

   **Why the nightly hadn't caught this:** the initial G36 nightly runs happened to use payloads where downloadCount had stabilized between baseline capture and verify (small time window; asset not being pulled by real users). Only sustained real-world use would have exposed the drift — and by then the guardrail would look flaky rather than broken. Reference memory added: `reference_gh_release_view_downloadcount.md`.

3. **Reusable publish workflows had no self-defense; caller-must-gate contract was undocumented.** `.github/workflows/reusable-publish-release.yml` + `.github/workflows/reusable-docker-publish.yml` have no `dry_run` / `no_publish` input of their own. Every step below is unconditionally destructive (git tag push + `gh release create` in the tarball reusable; `docker buildx imagetools create` alias onto all real Docker Hub tags in the docker reusable). Safety of the whole L1 guard layer depends entirely on the two current call sites gating `uses:` at the job level. Current callers (`build-release.yml` publish job, `acceptance-only.yml` publish job, `docker-build-release.yml` publish-and-cleanup job, `docker-acceptance-only.yml` publish-and-cleanup job) all gate correctly, but the dependency on caller-side gating was undocumented — a future new caller could invoke either reusable from an ungated context and stomp real release artifacts the instant the workflow fires.

   **Fix:** header-comment "CALLER-MUST-GATE contract" section added to both reusables explicitly documenting the requirement + linking to each current caller's gate pattern for reference; plus a preflight step at the top of each reusable's job that fails loudly if any required input is empty (`[[ -z "${INPUT}" ]] && exit 1`). The preflight closes the runtime side: even if a future caller wires the reusable with an empty candidate_tag / artifact_name, the destructive ops never fire.

**Systemic lesson:** the recovery-path smoketest itself SHIPPED green (G36's `First fully-green end-to-end smoketest run: 34952720263`), and BATS tests all passed against the mock payloads — but the mock payloads had the same wrong-expectation bug that the real script had (both hashed the raw payload without stripping downloadCount, so both matched trivially in test). Two lessons for future recovery-path-adjacent work:

- **"First-green nightly run" and "audit-clean" are different signals.** A workflow that runs successfully end-to-end has proven only that its happy path completes; it hasn't proven its error paths or its guardrails behave correctly under real drift. Post-ship code audit — reading the shipped scripts with a fresh critical eye + asking "under what conditions would this check silently pass when it shouldn't" — is a separate line of defense from "does the workflow go green."
- **Mock payloads inherit the script's blind spots.** BATS test coverage of `sha256(json_payload)` doesn't catch the projection bug because the mock emits the same json_payload the real gh would, and both hash-under-test use the same buggy jq expression. Catch this class by adding tests that flex the FIELDS being hashed (e.g. "downloadCount-only change must not alter hash") rather than only "hash is deterministic across identical inputs."

Both lessons apply beyond the recovery-path smoketest: any future guardrail-workflow that computes a mutation-detection hash over an external system's payload should include a fields-that-should-be-ignored test AND an audit-style read after first-green.

**Cross-check on the guard model (audit output, not a fix):** the defense-in-depth model documented in G36 remains firmly in place — 5 layers (L1 input flags on each destructive job, L2 preflight `assert-release-shipped.sh`, L3 canary-tag substitution passing `docker_tags=${CANARY_TAG}` so even a regressed L1 gate would only clobber a synthetic tag never real ones, L4a runtime state-unchanged verify, L4b canary-tag-absent check on Docker Hub) verified against actual file:line references in the smoketest workflow. The two latent bugs above only weakened L4a's diagnostics + false-positive rate; they did not create a new stomp path. Fix #3 (preflight in reusables) adds a small hardening to L1's fail-closed behavior at the reusable layer.

### G38 — Split-fix on the version.php trigger PR trips patch-prep-automation's delta gates  *(noted 2026-09-16)*

**STATUS: DOCUMENTED 2026-09-16** — not a code bug; the delta gates in `patch-prep-automation.yml` are correct as designed. Documenting the operator-side pattern that trips them so the next patch cycle doesn't repeat, plus recording the workflow_dispatch recovery path.

**Trigger event:** 8.4.1 patch cycle start on rel-840 (2026-09-16). The `version.php` bump PR (#14066) landed with `$v_patch = '1'` + `$v_tag = 'dev'` (missing the leading hyphen). Follow-up PR #14067 corrected `$v_tag` to `'-dev'`. Neither push individually satisfied `patch-prep-automation.yml`'s dev-cycle-entry gate:

- **#14066 push** (patch 0→1, tag='dev'): early-exit with `after $v_tag is 'dev', not '-dev'; not a dev-cycle entry, skipping.`
- **#14067 push** (patch stayed 1, tag corrected to '-dev'): early-exit with `$v_patch did not increase by exactly one (before=1 after=1); skipping to avoid scaffolding for a skipped patch.`

`release-prep.yml` had the same shape of skip on #14066 (`Branch rel-840 is not in an active dev cycle ($v_tag='dev', expected '-dev'); nothing to prep.`) — that surfaced first because release-prep runs on every rel-branch push, whereas patch-prep-automation only fires when `version.php` is in the diff.

**Why the gates are strict:**

Only `patch-prep-automation.yml` has the three delta gates that must ALL fire on a SINGLE push:

1. `$v_patch` incremented by exactly one.
2. `$v_tag = '-dev'` (with leading hyphen; distinguishes dev-cycle entry from release-prep's mid-flight `-dev` strip event that also touches `$v_patch` in some flows).
3. Major + minor unchanged.

`release-prep.yml` has a simpler gate: post-state `$v_tag = '-dev'` on the current tree (no before/after delta). Same hyphen requirement, different failure mode — release-prep re-fires cleanly on any subsequent rel-branch push whose `version.php` finally reaches `$v_tag='-dev'`, whereas patch-prep only fires when a single push crosses BOTH gates at once.

Splitting a fix across two PRs violates patch-prep's single-push convention because neither PR carries both conditions. Release-prep isn't affected by the split (as long as one of the PRs eventually lands `$v_tag='-dev'`) — that's why #14067 re-fired release-prep successfully while patch-prep still had to be manually dispatched.

**Recovery:** dispatch `patch-prep-automation.yml` manually with explicit inputs — the workflow_dispatch path bypasses the delta gates entirely and just opens the 2 patch-prep PRs:

```bash
gh workflow run patch-prep-automation.yml --repo openemr/openemr --ref master \
  -f rel-branch=rel-840 \
  -f target-version=8.4.1 \
  -f prev-version=8.4.0
```

Exercised 2026-09-16 (openemr/openemr run 35160554535); opened PRs #14071 (rel-side) + #14072 (master-side) successfully. `release-prep.yml` had already re-fired successfully on the #14067 corrective push because its gate is simpler (post-state `$v_tag='-dev'` is sufficient, no delta requirement).

**Prevention:** [Quick action 2](../docs/RELEASE_PROCESS.md#2-start-a-new-patch-release-cycle-on-an-existing-rel-branch) in `RELEASE_PROCESS.md` updated to spell out the single-PR + hyphen requirements explicitly, with a pointer to this gap for the recovery pattern.

**Design choice worth remembering (why NOT weaken the gates):**

The delta gates could technically be relaxed — e.g., accept two consecutive pushes as long as their combined state matches (patch++ AND tag='-dev') — but doing so would trade a rare operator inconvenience (split-fix, easily recovered via workflow_dispatch) for a fragile "combined state" tracking mechanism that would need to reason about push order, intervening pushes, force-pushes to the rel branch, and cross-run state. The delta gate is deliberately strict because "one clean push per patch-cycle entry" is the operator convention worth enforcing, and the workflow_dispatch escape hatch is already present for the exception cases.

### G39 — `PatchPrepReleaseTargetsMutator` didn't strip `next` from master row  *(SHIPPED 2026-09-16)*

**STATUS: SHIPPED 2026-09-16** — code fix + 4 new BATS-adjacent PHPUnit tests. Also opens a small doc question about the finalize-time `next` re-add being load-bearing across the ship→patch-prep sequence (see "Design note" below).

**Trigger event:** 8.4.1 patch cycle start on rel-840 (2026-09-16). Master-side patch-prep PR #14072 correctly added the new `- branch: rel-840 / docker_tags: 8.4.1,next / openemr_version_ref: rel-840` row but left the master row's existing `docker_tags: 8.5.0,dev,next` untouched. Result: **two rows claiming `next`** — master (8.5.0 dev) AND rel-840 (8.4.1 patch dev). Docker Hub's `next` tag can only point at one image at a time; the orchestrator's next run would push both, whichever ran last wins, and the tag would flap between them on each subsequent cycle.

**Why it went latent this long:** patch-prep-automation.yml shipped 2026-07-01 via workstream 6 (see [G12](#g12--patch-cycle-bootstrap-on-rel--requires-manual-sql-skeleton--docker-scaffolding--master-file-rename--workstream-6-design)). Between then and now the only patch-cycle exercise was the 8.1.1 transition — but rel-810 was the current-latest at that point (no post-shipping `next` on master's row), so the strip was a no-op regardless. This is the first patch-cycle where a `latest` had shifted OFF the rel line during a prior finalize, leaving master carrying `next` post-finalize.

**Diff between PatchPrep + BranchCut mutators (before fix):**

`BranchCutReleaseTargetsMutator::bumpMasterDockerTags` (already correct) does three things to the master row on branch-cut events: (1) bump the bare `X.Y.0` version tag's minor, (2) drop `next`, (3) keep `dev`. That's how rel-840 branch-cut PR #13926 correctly transitioned master's `docker_tags: 8.4.0,dev,next` → `docker_tags: 8.5.0,dev` (next moved to the new rel-840 row).

`PatchPrepReleaseTargetsMutator` (before this fix) only did two things: (1) insert the new dev row for the patch cycle, (2) drop any `unreleased: true` placeholder rows for the target branch. Never touched the master row's docker_tags — which is fine when master doesn't have `next` to begin with, but wrong when it does (as post-finalize state has).

**Fix (this PR):** add `stripNextFromMasterRow()` to `PatchPrepReleaseTargetsMutator` (mirrors `BranchCutReleaseTargetsMutator::bumpMasterDockerTags` minus the version-bump; just the strip half). Called between insert-new-dev-row and the final YAML sanity check. Idempotent: no-op if master row has no `next` (protects the historical patch-prep cases where the strip wasn't load-bearing). 4 new PHPUnit tests: strips-when-present, idempotent-when-absent, idempotent-across-reruns, comments-and-ordering-preserved.

**Recovery for #14072 specifically:** #14072 was already open when this gap was found. Fix landed AFTER the PR was opened; two paths considered:
- (a) Merge #14072 as-is, then follow-up PR to strip `next` from master. Simple, one-off.
- (b) Wait for this fix to land, then re-dispatch `patch-prep-automation.yml --ref master` with the same rel-branch/target/prev inputs — the workflow force-pushes to the existing `patch-prep/rel-840-master` branch on peter-evans re-run, so #14072 gets regenerated with the strip applied.

**Chose (b), exercised 2026-09-16** (run 35174594744): master row went from `docker_tags: 8.5.0,dev,next` → `docker_tags: 8.5.0,dev`, rel-840 dev row correctly retained `docker_tags: 8.4.1,next`. Only one row claiming `next` post-fix. #14072 subsequently merged 2026-09-17.

**Design note (open question, worth remembering):** the `next` re-add on the master row happens at finalize time via `PostReleaseTargetsMutator` (fires on release-finalize/<rel-branch> merge; put `next` back on master since no rel branch is currently claiming it post-ship). That's followed by the operator's next-patch-cycle bump PR (which triggers patch-prep-automation), which now strips it again. The re-add + strip pair essentially cancels out over the ship→patch-prep window. Two design alternatives worth considering later:

1. Drop the finalize-time re-add. Between ship and next-patch-prep, `next` is "unclaimed" — which is arguably the correct semantic (no active dev cycle claiming it). But it does mean a docker orchestrator tick in that window would push nothing tagged `next`, leaving the last-shipped image without that alias for potentially days. Not great for `docker pull openemr/openemr:next` users.
2. Have finalize add `next` to the JUST-SHIPPED rel row (alongside `latest`) instead of to master. That row already carries `latest`; adding `next` there means "this image is both the latest published AND the current forward-looking tip until the next patch cycle starts." Then patch-prep only needs to move `next` off THAT row when the new patch dev row takes over, not off master. Slightly different mental model but eliminates the master-row bounce.

Neither is in scope for this fix; the current cancel-out behavior is correct as long as both mutators are in sync. Filed here so a future release-targets refactor can revisit.

### G40 — Docker Upgrade Process test's recreate wait_for_healthy clocked out 5s before Apache started  *(SHIPPED 2026-09-17)*

**STATUS: SHIPPED 2026-09-17** — timeout bump from 600s to 1200s on the recreate-boot `wait_for_healthy` call in `docker/container_benchmarking/test_suite.sh`. Does NOT weaken the test — the upgrade + Apache start completed correctly on the failing run, the 600s window just no longer fit.

**Trigger event:** Master-side patch-prep PR openemr/openemr#14072 (8.4.1 dev cycle on rel-840, adding `fsupgrade-15.sh`). Container Functionality release check failed with `Container did not become healthy after recreate` on both attempts of both matrix cells. Container health log showed `curl: (7) Failed to connect to localhost:80` right up to the 600s deadline, then the test's own captured stdout showed:

```
Completed: Processing fsupgrade-15.sh upgrade script
Version marker updated to: 15
OpenEMR upgrade completed successfully
[TIMING] Total script execution time: 605.0s before Apache start
Starting Apache!
[Thu Sep 17 03:26:07] Apache/2.4.68 configured -- resuming normal operations
```

Missed the 600s window by 5s despite the upgrade succeeding.

**Root cause:** `test_suite.sh:1442` sets `sites/default/docker-version=1` deliberately (worst-case starting point) so openemr.sh walks EVERY `fsupgrade-N.sh` from 2 up to the current `/root/docker-version`. That's the point of the test — catch accidental regressions on ANY prior fsupgrade script, not just the one the PR added. Total pre-Apache time therefore grows linearly with N (14 scripts currently, ~5s each on the runner + SQL upgrade + SSL/cert/config setup = ~600s at N=15). Every future patch cycle adds another script and pushes further past the threshold. Sites=1 is intentional and worth keeping (confirmed 2026-09-17); the timeout was the load-bearing wrong value.

**Fix (this PR):** two changes, both scoped to the recreate step:

1. Bump the recreate-boot `wait_for_healthy` timeout from 600s to 1200s (only that one call site — the sibling `wait_for_healthy` calls that don't run the full upgrade cascade stay at 600s).
2. Bump the openemr healthcheck's `start_period` in the recreate compose override from 10m (base) to 20m (matches the wait_for_healthy budget). Without this, `wait_for_healthy` would return early on Docker's `unhealthy` verdict — the base healthcheck's `start_period: 10m + interval: 1m * retries: 3` produces `unhealthy` ~13m after startup if Apache isn't up, and wait_for_healthy short-circuits on that state (`test_suite.sh:151-154`). Keeping start_period >= max_wait means the container can only be `starting` or `healthy` for the whole window. Healthcheck fields kept explicitly in sync with the base (retries, interval, timeout, etc.) rather than relying on compose partial-merge semantics.

Adds a long inline comment on both changes documenting why THIS wait is bigger than the others, the sites=1 rationale, the paired healthcheck + wait_for_healthy budget requirement, and the "1200s = a real regression" tripwire.

**Why the G34 fix wasn't enough:** G34 fixed the `check_upgrade` guard failure on branch-cut PRs where `/root/docker-version` was AHEAD of the git-cloned code copy (bind-mount override pins them equal across the recreate wipe). That fix works correctly — the upgrade DOES run on #14072. The remaining problem was orthogonal: the upgrade itself takes longer than the healthcheck timeout. G34 unblocked the guard; G40 gives the guard's downstream work enough time to finish.

**Design note (informed by 2026-09-17 review):** the sites=1 choice trades runtime for regression coverage. Alternatives considered + rejected: (a) sites=N-1 → test only the newest script — fast (~5s) but loses coverage of prior scripts; (b) hybrid where PR-triggered runs use sites=N-1 and a weekly cron uses sites=1 — more infrastructure without a demonstrated need. Sites=1 is worst-case-realistic (any user upgrading from an old install hits this path). Keeping it, paying the ~600s per PR for now. If this cost becomes onerous, hybrid is the escape hatch.

**Prevention:** none needed — the timeout accommodates ~40 more patch cycles at the current per-script cost before hitting 1200s again. If it does hit, the inline comment names the next step (investigate real slowdown or bump timeout further).

**Outcome (2026-09-17):** #14081 (G40 fix) landed; #14072 close/reopened to force fresh CI against master with the bump applied (fresh Functionality release run 35182676471 succeeded). #14072 then merged the same day. Post-CodeRabbit review a second commit landed within the same PR that also extends the recreate compose override's healthcheck `start_period` from 10m to 20m (paired with the wait_for_healthy budget), sidestepping a latent early-return on Docker's `unhealthy` verdict that would have capped the extended wait at ~13m.

### G41 — `PostReleaseTargetsMutator` didn't strip `latest` from a prior-patch row on the same rel branch  *(SHIPPED 2026-09-18)*

**STATUS: SHIPPED 2026-09-18** — code fix + 2 new PHPUnit tests. Same class of oversight as G39 (sibling mutator with a missed-strip case on the multi-row pattern).

**Trigger event:** Master-side release-finalize PR openemr/openemr#14069 (auto-generated for 8.4.1 on rel-840). The diff correctly transitioned the new 8.4.1 row's tags from `8.4.1,next` → `8.4.1,latest` + `openemr_version_ref: rel-840 → v8_4_1`, but **left the prior 8.4.0 row's `latest` intact** — so master's `release-targets.yml` would end up with two rows claiming `latest` (8.4.0 and 8.4.1). Docker Hub can only point `latest` at one image at a time; the orchestrator's next tick would push both, and the tag would flap between them on every subsequent cycle.

**Root cause:** `PostReleaseTargetsMutator::shuffleSlots` Step 1 loop (the "drop `latest` from any other row" pass) used `$row['branch'] === $relBranch` as the skip condition, which incorrectly protected EVERY row on the current rel branch — including prior patch rows carried forward via the multi-row pattern (openemr/openemr#12656). Original intent was "skip the just-shipped row"; the mutator identifies that specific row earlier via the `openemr_version_ref` check (matching either the rel-branch tip or an active version tag for that branch) and stores it as `$relRow`, but the loop's skip condition didn't reference `$relRow`.

**Why it went latent this long:** none of the prior patch-ship exercises produced a multi-row-same-branch state at finalize time. 8.2.0 shipped 2026-07-08 (rel-820 had only one row). 8.3.0 shipped 2026-08-18 (rel-830 had only one row). 8.4.0 shipped 2026-09-13 (rel-840 fresh cut; only one row). 8.4.1 was the first patch release since the multi-row pattern landed — and its patch-prep left both `8.4.1,next` (new) and `8.4.0,latest` (kept alive per multi-row semantics) on rel-840, which is exactly the shape the Step 1 loop bug-protected.

**Fix (this PR):** one-line change replacing the skip condition — `$row['branch'] === $relBranch` → `$row === $relRow`. Row-object identity comparison (both `$rows` and `$relRow` are the same associative arrays from `indexRows()`, so PHP's `===` on arrays performs strict element-wise comparison — sufficient here since indexRows produces stable structures). 2 new PHPUnit tests: (a) mirrors the real rel-840 scenario and asserts only one row carries `latest` after finalize; (b) idempotency across reruns.

**Recovery for #14069 specifically:** #14069 is auto-generated by release-prep.yml's finalize path (fires on release-finalize/<rel-branch> merge OR on rel-branch push that force-pushes the paired conductor branch). Same recovery shape as G39's #14072 case:
- (a) Merge #14069 as-is, then follow-up PR to strip `latest` from the 8.4.0 row. Simple, one-off.
- (b) Wait for this fix to land, then trigger release-prep.yml on rel-840 (either by pushing to rel-840 or by workflow_dispatch) — peter-evans force-pushes the existing `release-finalize/rel-840` branch, so #14069 gets regenerated with the strip applied. **Recommended** — matches G39's pattern.

**Same class of oversight as G39:** G39 was the sibling patch-prep mutator missing a strip of `next` from the master row when the multi-row pattern kept `next` there through finalize. G41 is the sibling finalize mutator missing a strip of `latest` from a prior-patch rel-branch row when the multi-row pattern keeps that row alive. Both are "the strip loop only skipped the *actively-being-updated* row's *branch*, not the row itself." The two fixes rhyme.

**Followup consideration (deferred):** worth a repo-wide audit of any release-targets mutator with a `$row['branch'] === $relBranch`-shaped skip condition, in case any others have the same shape latent for a future multi-row scenario. `BranchCutReleaseTargetsMutator::bumpMasterDockerTags` doesn't use this pattern (it targets master-only) so it's fine. Only `PostReleaseTargetsMutator` (fixed here) and `PatchPrepReleaseTargetsMutator` (fixed in G39) have the risk shape and both are now covered.

**Outcome (2026-09-19):** #14111 landed 2026-09-18. A subsequent PR to rel-840 fired release-prep.yml which regenerated #14069 with the strip applied (run 35431909596). Diff verified: master row's `docker_tags: 8.5.0,dev,next` retained (finalize-time re-add per the design note), rel-840's `8.4.1,next` correctly promoted to `8.4.1,latest` + `openemr_version_ref: v8_4_1`, rel-840's `8.4.0,latest` correctly stripped to `8.4.0` (only one row claiming `latest` post-fix). No manual follow-up strip PR needed.

### G42 — Acknowledgements page mishandled co-authors: uncounted trailers, GitHub-noreply duplicates, bot-filter miss  *(SHIPPED 2026-09-19)*

**STATUS: SHIPPED 2026-09-19** across three PRs in openemr/website-openemr: #220 (co-author trailer counting), #221 (GitHub username → real-name canonicalization + `openemr-release-bot` in NON_HUMAN_NAMES). All three surfaced on the 8.4.1 release-docs cycle; the release-docs generator lives in openemr/website-openemr but the doc entry is captured here because it's a release-mechanism concern.

**Trigger event:** Release-docs PR openemr/website-openemr#219 (auto-generated 8.4.1 acknowledgements page). First-generation content showed three related bugs:

```
- Brady Miller (6 commits)
- bradymiller (6 commits)          ← duplicate of Brady Miller via noreply-email co-author trailers
- Jerry Padgett (4 commits)
- Stephen Waite (2 commits)
- openemr-release-bot (2 commits)  ← bot slipped filter via bare-name co-author trailer
- Eric Stern (1 commit)
- kojiromike (1 commit)             ← GitHub username instead of real name (Michael A. Smith)
```

**Root causes (three related surfaces):**

1. **Co-authored-by trailers weren't counted at all.** The generator's `git log --format=%aE%x09%aN` fetched only primary author fields. Co-authors on commits (via `Co-authored-by:` trailers, the GitHub-standard multi-author syntax) got zero credit. Fixed openemr/website-openemr#220 by widening the format to include `%(trailers:key=Co-authored-by,valueonly=true,unfold=true,separator=%x1e)` and emitting one record per co-author for full per-commit credit.

2. **Duplicate rows from GitHub noreply co-authors.** Once co-authors were counted, primary commits `Brady Miller <brady.g.miller@gmail.com>` + co-author trailers `bradymiller <278968+bradymiller@users.noreply.github.com>` on the same person appeared as two rows because email-based grouping + case-insensitive name merge both missed the connection. Fixed openemr/website-openemr#221 with a `GitHubUserResolver` that extracts the username from noreply-email format (`<id>+<username>@users.noreply.github.com` or bare `<username>@users.noreply.github.com`) and canonicalizes to the user's GitHub profile display name via `GET /users/{username}`. One API call per unique username (deduplicated); fails gracefully to username fallback on any API error.

3. **`openemr-release-bot` (no `[bot]` suffix) slipped the filter.** Bot primary commits are `openemr-release-bot[bot]` (caught by `str_ends_with '[bot]'`). But conductor-generated commits carry a `Co-authored-by: openemr-release-bot <release-bot@openemr.invalid>` trailer — no `[bot]` suffix, non-GitHub-noreply email so the username-canonicalization path can't help either. Fixed by adding `openemr-release-bot` to `NON_HUMAN_NAMES` (in the same #221 PR).

**Systemic lesson:** the acknowledgements generator receives strings from an external source (git commit metadata, incl. hand-crafted trailer values) that don't necessarily match its internal dedup + filter models. Three variations of the same class of mismatch surfaced together on the first patch-cycle exercise. Future release-doc changes involving new metadata sources should: (a) canonicalize to a stable identity early in the pipeline before dedup, (b) include per-source integration tests exercising realistic trailer / noreply / bot-name shapes, (c) document what the canonicalization is + isn't handling so future contributors don't need to re-derive the failure modes.

**Outcome (2026-09-19):** all three PRs merged. Release-docs regenerated post-fix (run 35432004291) — page now shows clean 5-row list with Brady Miller correctly at 13 commits (primary 6 + co-author 6 merged + 1 from a subsequent backport PR), Michael A. Smith replacing `kojiromike`, and `openemr-release-bot` dropped. Full expected shape rendered.

**Followup consideration (deferred):** any co-author using a personal email (not a GitHub noreply) that DOES differ from their primary spelling would still slip through the API canonicalization path. Would require either a project-level `.mailmap` file (git-native canonicalization; would need generator-side application to trailer values since git's `%(trailers:...)` doesn't apply mailmap) or continued hand-curation via `NON_HUMAN_NAMES`. Not currently needed — nothing in the 8.4.1 range triggered this — but worth remembering for future non-noreply co-author-based duplicates.

### G43 — `build-release.yml`'s acceptance-gate was tied to `dry_run` so ship-release dry-run silently skipped the acceptance matrix  *(SHIPPED 2026-09-19)*

**STATUS: SHIPPED 2026-09-19** as a single PR that decouples the acceptance-gate skip from `dry_run` and updates the one existing caller that legitimately wants to skip acceptance to use the new dedicated flag.

**Trigger event:** the 8.4.1 ship-release dry-run (run 35470821033, 2026-09-19) completed in ~4 min — just preflight + package build. The `Acceptance gate` sub-job was SKIPPED. Brady flagged: "accept should not skip" — dry-run is meant as a full rehearsal, so exercising the acceptance matrix IS the point. Skipping it means dry-run only exercises the preflight + build step, not the full ship path that real ship depends on.

**Root cause:** `build-release.yml`'s acceptance-gate job carried `if: '!inputs.dry_run'`. Two callers, two intents conflated:

- **`ship-release.yml`** dry-run-build job — wants acceptance-gate TO run (full rehearsal semantic).
- **`recovery-path-smoketest.yml`** source-artifact dispatch — wants acceptance-gate SKIPPED (already runs its own variant-A + variant-B acceptance-only matrices downstream; running it here duplicates ~30 min of work).

Both callers passed `dry_run=true` (the appropriate publish suppression). The acceptance-gate skip was a second concern piggybacked on the same flag — historically justified by "the acceptance gate exists to prevent broken tarballs from reaching the GitHub releases page, so it's redundant when publish is skipped" (per the file's own header comment). That reasoning holds for the smoketest (which explicitly delegates acceptance downstream) but not for ship-release's dry-run (whose whole point is a full rehearsal).

**Fix (this PR):** decouple with a new `skip_acceptance_gate` input on `build-release.yml` (default `false`). Change acceptance-gate `if:` from `!inputs.dry_run` → `!inputs.skip_acceptance_gate`. Update `recovery-path-smoketest.yml`'s build-release dispatch to explicitly pass `skip_acceptance_gate=true`. Ship-release's dry-run-build call doesn't pass `skip_acceptance_gate` (so acceptance-gate runs).

**Runtime impact:** ship-release `mode=dry-run` runtime goes from ~4 min → ~30-40 min (full acceptance matrix). That's the intended trade-off — high-confidence rehearsal is the point.

**Safety analysis (critical — no stomp-guard regression):** the smoketest's 5-layer guardrail model is completely orthogonal to the acceptance-gate skip. The change cannot weaken any layer:

- **L1 (input flags):** build-release's `publish` job stays gated on `!inputs.dry_run` (unchanged). Whether acceptance-gate runs or not is invisible to publish's dry-run gate.
- **L2 (preflight):** `assert-release-shipped.sh` unchanged.
- **L3 (canary substitution):** docker-only, unchanged.
- **L4a (runtime verify):** `recovery-smoketest-verify.sh` checks `publish-job-status=skipped` on the acceptance-only run IDs (variant A + variant B). Doesn't inspect build-release's internal jobs — build-release's acceptance-gate status is invisible to the L4a check.
- **L4b (canary tag absent):** docker-only, unchanged.

Worst-case regression scenarios traced:
1. Workflow lands without smoketest update: smoketest's build-release would run acceptance-gate (~30 min extra work). No stomp risk — publish still gated by `dry_run=true`. Cost is only runtime.
2. Smoketest update lands without workflow change: GHA rejects "unknown input `skip_acceptance_gate`". Loud fail, no silent stomp.
3. Someone removes `skip_acceptance_gate=true` from smoketest: same as (1). Loud runtime cost, no stomp.

Both edits land in the same PR to eliminate window (1)/(2).

**Cross-check on `docker-build-release.yml`:** untouched — its `dry_run` input has a different semantic (smoketest-support: skip acceptance-gate + publish-and-cleanup, preserve candidate tag for downstream consumption). Docker smoketest continues to use `docker-build-release.yml` dry_run as-is. Unrelated to this fix.

**Systemic lesson:** flag-purpose conflation (one boolean serving two independent concerns) is a common workflow-YAML failure mode. When two callers use the same input for different reasons ("suppress publish" vs "skip acceptance work already covered downstream"), split into two independent inputs even if all current callers happen to want both. The alternative — one caller silently getting the wrong behavior — is exactly what happened here for ~6 months of ship-release dry-runs.

### G44 — `PatchPrepReleaseTargetsMutator` row template omitted `gate_with_acceptance: true`; every patch-cycle docker publish would silently skip acceptance  *(SHIPPED 2026-09-20)*

**STATUS: SHIPPED 2026-09-20** across two mutator changes in the same PR + defense-in-depth backfill at finalize. Fourth stomp-adjacent mutator gap in the 8.4.1 patch-cycle series (G39/G41/G44 = 3-of-3 mutator families had a "missed field" bug the pattern surfaced).

**Trigger event:** review of the regenerated openemr/openemr#14069 finalize diff for 8.4.1 (2026-09-20, hours before ship). The promoted rel-840 row read:
```yaml
- branch: rel-840
  docker_tags: 8.4.1,latest
  openemr_version_ref: v8_4_1
```
No `gate_with_acceptance: true`. The 8.4.0 row above it (`- branch: rel-840 / docker_tags: 8.4.0 / openemr_version_ref: v8_4_0 / gate_with_acceptance: true`) HAS the field because branch-cut inserted it; patch-prep-inserted rows didn't.

**Root cause:** `PatchPrepReleaseTargetsMutator::renderRelRowLines()` emitted a 3-line row template (`- branch: / docker_tags: X.Y.P,next / openemr_version_ref: <relBranch>`). `BranchCutReleaseTargetsMutator`'s equivalent template is 4 lines — it includes `gate_with_acceptance: true`. `PostReleaseTargetsMutator`'s promotion pipeline (`pinRelBranchVersionRef` + `shuffleSlots`) doesn't touch the field either — it flows patch-prep's row shape forward without adding anything.

**Downstream effect:** `docker-release-orchestrator.yml` reads `.github/release-targets.yml`, fans out one `docker-build-release.yml` dispatch per row, and passes `gate_with_acceptance=<row's value>`. A row without the field → `gate_with_acceptance=false` → docker-build-release takes the **non-gated publish path** that pushes directly to final tags **without running the acceptance-gate matrix**. Every patch-cycle docker publish (not just 8.4.1) would silently skip acceptance. Stomp-adjacent — the docker image ships but with zero pre-publish acceptance signal.

**Fix (this PR — two changes, defense in depth):**

1. **`PatchPrepReleaseTargetsMutator::renderRelRowLines`** — add `  gate_with_acceptance: true` to the row template. Matches branch-cut. Future patch-preps insert rows correctly.

2. **`PostReleaseTargetsMutator::ensureGateWithAcceptanceOnShippedRow`** (new step) — after promotion, backfill `gate_with_acceptance: true` on the just-shipped row if missing. Covers rows inserted by pre-G44 patch-prep (the 8.4.1 case specifically) so re-firing release-prep produces a correct finalize PR. Idempotent (no-op when field already present, e.g. branch-cut-inserted rows).

Legacy rel branches (`rel-800`, `rel-704`) predate the acceptance-package infrastructure and would break docker orchestration if `gate_with_acceptance: true` were added (workflow_call would fail to resolve the missing reusable). Excluded via a `LEGACY_REL_BRANCHES_WITHOUT_ACCEPTANCE` constant.

**Recovery for #14069 specifically:** #14069 was already open. Re-fire release-prep.yml on rel-840 (push or workflow_dispatch) after this fix lands. PostRelease's new backfill step will add `gate_with_acceptance: true` to the promoted row. Peter-evans force-pushes `release-finalize/rel-840` → #14069 regenerates with the field. Same recovery pattern as G39/G41.

**Timing:** flagged during the 8.4.1 dry-run review, hours before real ship. This fix is a ship blocker — without it, 8.4.1's docker publish silently skips acceptance.

**Cross-check — this is the third mutator with a "missed field" bug in the 8.4.1 cut cycle:**
- G39: `PatchPrepReleaseTargetsMutator` didn't strip `next` from master row
- G41: `PostReleaseTargetsMutator` didn't strip `latest` from prior-patch row on same branch
- G44 (this): `PatchPrepReleaseTargetsMutator` row template omitted `gate_with_acceptance: true`; `PostReleaseTargetsMutator` didn't add it during promotion

**Systemic lesson:** the mutator family shares a common bug shape — they were originally written for the branch-cut case (fresh new rel branch → simple state), then extended for the patch-cycle case (multi-row + carried-forward-fields → complex state). Each extension missed a case that the branch-cut version handled implicitly. All three fixes have the same shape: "when the mutator emits/promotes a row, ensure all the fields the branch-cut equivalent emits are present." Future mutator changes for release-targets.yml manipulation should audit against `BranchCutReleaseTargetsMutator`'s row templates as the canonical shape; anything the branch-cut mutator sets should be set (or preserved) by every downstream mutator.

Consider (deferred): a `RelRowTemplate` shared class or trait that all three mutators reference, so template changes propagate consistently. Would eliminate the "missed field" bug class entirely by construction. Not in scope here — the three fixes together close the immediate hole, and the shared class is a bigger refactor worth doing when we're not on a ship deadline.

### G45 — `assert-inputs-nonempty.sh` (G37 preflight) not in byte-identical manifest; 8.4.1 publish crashed exit 127  *(SHIPPED 2026-09-20)*

**STATUS: SHIPPED 2026-09-20.** First real end-to-end exercise of ship-release full-auto/semi-auto pipeline on a rel branch surfaced the gap. First hit at 8.4.1 ship on 2026-09-20 06:26:38 UTC — the publish job of build-release-on-tag run 35493672033 exited 127 with `.github/scripts/assert-inputs-nonempty.sh: No such file or directory` **after** all 8 acceptance cells passed and the annotated tag `v8_4_1` was already minted by release-prep's finalize job. Zero data loss (tag exists; GH Release object never created; packages sitting as run artifacts).

**Root cause:** G37 (#14050) added `.github/scripts/assert-inputs-nonempty.sh` as a belt-and-suspenders preflight guard on `reusable-publish-release.yml`'s destructive tag-push + release-create steps — protecting against empty `VERSION`/`RELEASE_TAG`/`VERSION_BRANCH`/`ARTIFACT_NAME` inputs slipping past `required: true` (which validates declaration, not non-empty value). The script landed on master. The **manifest entry for byte-identical sync was omitted**. Rel-840 (and rel-820/830) got the reusable workflow via existing manifest entry, but not the script the workflow's preflight step calls. When `reusable-publish-release.yml` ran under `build-release-on-tag.yml` on rel-840, checkout replaced the workspace with rel-840's tree, the script was absent, and the shell run failed with exit 127 before the preflight could execute.

Ironic dimension: the preflight added specifically to catch publish-input bugs was itself the one thing not deployed where it runs.

**Fix (this PR):** one-line addition to `.github/byte-identical.yml`, patterned exactly on the existing `create-release-tag.sh` entry (Phase 10e-5) — same runtime-resolution rationale, same `exclude-branches: [rel-800]` (that branch predates the release-mechanism entirely and doesn't carry `reusable-publish-release.yml`).

**Recovery for 8.4.1 specifically:** merge this PR → sync-byte-identical.yml fires on master push → auto-generates sync PR to rel-840 (and rel-820, rel-830) carrying the missing script → merge that sync PR → re-run the failed Publish job on run 35493672033. GH Actions "re-run failed jobs" reuses the artifact uploaded by build-package (still cached), so no rebuild + no re-acceptance. Just publish (~2min). `create-release-tag.sh` is idempotent on the (tag-exists + release-doesn't) case, which is exactly the post-failure state — it'll create the GH Release object + upload package assets.

**Cross-check — no sibling manifest gaps in the same PR:** grepped `reusable-publish-release.yml` for every `.github/scripts/…` reference; `assert-inputs-nonempty.sh` is the only one missing from the manifest. `create-release-tag.sh` is already there (Phase 10e-5). No other scripts called from that reusable.

**Systemic lesson:** every new script called from a reusable-workflow that a rel branch's `checkout@v* → uses: ./…` pipeline can hit needs a matching manifest entry. The load-time-vs-runtime-resolution distinction (workflow YAML parsed at dispatch time from the target branch's tree, but `run:` shell scripts resolved at execution time from the same tree) means both categories carry the same "must exist on branch" requirement — but the failure modes are different (missing workflow → workflow-not-found at dispatch, refuses to start; missing script → runtime shell failure mid-job). The failure mode difference makes the script case easier to miss during author review. Consider (deferred): a `validate-byte-identical.sh`-style check that greps every `.github/workflows/reusable-*.yml` for `.github/scripts/…` references and asserts each is present in the manifest. Would prevent this exact bug class by construction. Not in scope here — the one-line fix is what the ship needs today; the reviewer-tool is a follow-up when we're not on a live ship.

### G46 — `acceptance-docker.yml` concurrency-group collision cancelled 8.4.1 docker publish mid-ship  *(SHIPPED 2026-09-20)*

**STATUS: SHIPPED 2026-09-20.** Third ship-day-of-8.4.1 gap surfaced in the finalize-merge → docker cascade. Immediately after the manual Finalize PR merge fired `docker-release-orchestrator.yml`, the 6-row per-branch fanout raced against a single concurrency group inside `acceptance-docker.yml`. The 8.4.1,latest row (the whole reason for the ship) drew the short straw: its acceptance-gate started at 08:22:50 UTC on run 35498659392 and was cancelled 17 seconds later when a competitor row's acceptance-gate entered the same group. `publish-and-cleanup` skipped as a consequence. Docker Hub had the preserved candidate tag; final tags (`8.4.1`, `8.4.1-2026-09-20`, `latest`) never got aliased.

**Root cause:** `.github/workflows/acceptance-docker.yml` concurrency group was:

```yaml
group: acceptance-docker-${{ github.ref }}-${{ github.event_name == 'schedule' && 'schedule' || 'ondemand' }}
cancel-in-progress: ${{ github.event_name != 'schedule' }}
```

Reusable-workflow calls inherit the caller's `github.ref` and `github.event_name`. When `docker-release-orchestrator.yml` fires on Finalize-merge push, orchestrator's `event_name` = push, `ref` = master. Both propagate through `docker-build-release.yml` and into `acceptance-docker.yml`. Every per-row acceptance-gate collapses into the same `acceptance-docker-refs/heads/master-ondemand` group with `cancel-in-progress: true` — one active at a time, newest wins.

Coin-flip race, not deterministic cascade: whichever rows happened to have acceptance-gate windows that didn't overlap a competitor's arrival survived (8.2.0 + 8.5.0,dev,next succeeded on 2026-09-20); rows whose windows did overlap cancelled (8.4.1,latest + 8.4.0 + 8.3.0 all failed).

**Scope of exposure:**

- **Push-triggered orchestrator (Finalize-merge fanout): AFFECTED.** This is what bit us today. Prior ships (8.3.0 / 8.4.0) had the same structural exposure but drew a luckier race.
- **Daily scheduled orchestrator (06:15 UTC):** NOT affected. `event_name = schedule` → `cancel-in-progress: false` → parallel row calls queue serially instead of cancelling. All rows complete (~1h × N — the ~07:15 buffer in `reference_rel_branch_build_duration.md` reflects this serialization).
- **Daily release-mechanism-smoketest:** NOT affected. Uses `dry_run: true` on `docker-build-release.yml` → acceptance-gate `if: gate_with_acceptance && !dry_run` = false → `acceptance-docker.yml` never called → no group participation.

**Fix (this PR):** differentiate the group by `inputs.to_tag` when set — unique per-row candidate suffix on the `workflow_call` path (from `docker-build-release.yml` on original ship, or from `docker-acceptance-only.yml` on recovery). Direct PR/push/schedule triggers leave `inputs.to_tag` empty and fall back to the pre-G46 bucket, preserving existing behavior (PR runs still cancel their own older commits; schedule runs still queue). `cancel-in-progress` line unchanged.

```yaml
group: acceptance-docker-${{ github.ref }}-${{ inputs.to_tag || (github.event_name == 'schedule' && 'schedule' || 'ondemand') }}
cancel-in-progress: ${{ github.event_name != 'schedule' }}
```

**Recovery for 8.4.1 (already applied 2026-09-20 08:34-08:44):** dispatched `docker-acceptance-only.yml` with `source_run_id=35498659392` + `candidate_tag=release-candidate-35498659392-1` + `docker_tags=8.4.1,latest`. Ran full acceptance-docker matrix against the preserved candidate (no rebuild), published on green via `reusable-docker-publish.yml`, cleaned up candidate. Total time ~10 min. Design-intent recovery — Phase 10c's whole rationale is preserving the candidate for exactly this failure class.

**Cross-check on the multi-run cascade:** verified 8.2.0 (35498689225) and 8.5.0,dev,next (35498665668) actually did publish (`Publish + cleanup / Publish: success` + `Cleanup candidate tag: success`) — their acceptance-gate windows didn't overlap a competitor. Confirms the coin-flip framing: this bug won't cancel every row in a fanout, just the losers of the race.

**Systemic lesson:** reusable-workflow concurrency needs to think about the SHAPE of parallel calls, not just the direct-trigger case. `acceptance-docker.yml`'s original concurrency block was designed for direct triggers (PR, push, schedule) where one workflow per ref is the natural granularity. The workflow_call fanout pattern (multiple simultaneous calls per ref, differentiated by input) requires the input to feed the group key too. Broader implication: audit every reusable workflow with concurrency for the same latent-race shape — if the reusable takes a `workflow_call` input that identifies which "thing" is being processed (candidate tag, package version, artifact ID), that input should be part of the group when set. Deferred: enumerate all `.github/workflows/reusable-*.yml` concurrency blocks and check each against its `workflow_call` inputs for the same shape gap. Not in scope here.

### G47 — Item 3's two new composite actions were not added to `.github/byte-identical.yml`, broke every acceptance cell on the next sync PR to rel branches  *(SHIPPED 2026-09-22)*

**STATUS: SHIPPED 2026-09-22.** Second same-shape recurrence of the G45 gap in ~2 days -- new files referenced by an already-synced workflow but themselves not added to the manifest, so the reference resolves on master (where the files live) but fails on rel branches (where sync carried the reference but not the target).

**Trigger event:** Item 3 (openemr/openemr#14168) added two composite actions (`.github/actions/run-acceptance-group/`, `.github/actions/api-enable-artifact/`) and modified `acceptance-package.yml` + `acceptance-docker.yml` to reference them via `uses: ./.github/actions/<name>`. The modified workflows are already in `.github/byte-identical.yml` and sync to rel branches on every master push. The next auto-sync PRs (openemr/openemr#14169 rel-840, #14170 rel-830, #14171 rel-820, all opened 2026-09-22) failed EVERY acceptance cell with:

```
##[error]Can't find 'action.yml', 'action.yaml' or 'Dockerfile' under
'/home/runner/work/openemr/openemr/.github/actions/run-acceptance-group'.
Did you forget to run actions/checkout before running your local action?
```

Same shape on both fresh-install and wizard-install cells, both tar and zip variants, both amd64 and arm64 -- consistent across every acceptance-package + acceptance-docker cell that invoked a composite. The workflow reference resolved but the target action file didn't exist on the rel-branch checkout.

**Root cause:** Item 3's PR added the two composite dirs but didn't add corresponding entries to `.github/byte-identical.yml`. Same class of gap as G45 (assert-inputs-nonempty.sh script was added to master, referenced by a synced workflow, but manifest entry was missed). The bug shape: **when adding a file that an already-synced workflow references via `uses:` or `run:` a path-relative reference, always add the new file to the manifest in the same PR.**

**Fix (this PR):** two-line manifest addition patterned exactly on the existing `.github/actions/generate-app-token/**` entry (Phase 10b). `exclude-branches: [rel-800]` because rel-800 doesn't carry the acceptance-package or acceptance-docker callers (acceptance-surface section already excludes it), so the composites would be dormant there with no invoker.

**Recovery for the failing sync PRs:** merge this fix → sync-byte-identical.yml fires on master push → force-updates the existing sync PRs (peter-evans force-pushes) with the composite dirs included → their acceptance cells then have the composites to invoke → re-runs pass.

**Cross-check for related manifest gaps in Item 3's PR:** Item 3 added exactly two composite dirs, both under `.github/actions/`. No other new files. Both now in this PR's manifest entry. No sibling gap.

**Systemic lesson (repeat from G45, worth restating):** the pattern is "any new file at any path that an already-synced workflow references at runtime must land in the same PR as its manifest entry." G45 caught the script variant; G47 catches the composite-action-directory variant. Every future PR that adds a file to `.github/actions/` or `.github/scripts/` and touches a workflow that references it should audit the manifest. Deferred (still): the `validate-byte-identical.sh`-style check that greps every synced workflow for `uses: ./` and `run: .github/` references and asserts each is present in the manifest -- would prevent this bug class entirely by construction. Item 3 was the first observable "gap keeps recurring even though the pattern is documented" moment; the tool-side check keeps looking like the right answer.

### G48 — `sync-byte-identical.yml` same-path checkouts leak sparse-checkout config; broke sync PRs twice in three days  *(SHIPPED 2026-09-23)*

**STATUS: SHIPPED 2026-09-23.** `sync-byte-identical.yml` ran two `actions/checkout@v7` steps at the default `path: .` -- the first sparse-checked `.github/actions/generate-app-token` so the token-mint step could resolve `uses: ./.github/actions/generate-app-token`, the second full-checked-out the rel branch to apply master's FILES_ALL. `actions/checkout@v7`'s second-invocation `git sparse-checkout disable` on the same path only *partially* clears state -- residual sparse config lingers and blocks downstream git ops that touch paths outside the last sparse definition. Two consecutive sync failures traced to this before the fix landed:

**Failure 1 (2026-09-20, sync run 35502912896):** peter-evans/create-pull-request's `git add -- <every FILES_ALL path as literal arg>` staged the full manifest across all rel branches. Every path outside `.github/actions/generate-app-token/` (i.e. essentially all of them: docker workflows, release-prep scripts, `tests/Acceptance/**` globs, everything else) matched "outside your sparse-checkout definition" and was silently dropped from the index. Peter-evans then committed the empty index and opened sync PRs with **empty diffs**. Not caught pre-merge because the sync workflow's job conclusion was still `failure` on a downstream step -- the empty-diff PRs never had a chance to auto-merge -- but the pattern (job red for cryptic reasons + no-op sync PR) was misleading for the operator investigating.

**Failure 2 (2026-09-23, sync run 35811755599, Item 6 acceptance-dir reorg push):** `sync-byte-identical.sh`'s rename-sweep tried `git rm tests/Acceptance/AaLoginAcceptanceTest.php` (the old flat path being retired by master's reorg into `tests/Acceptance/Ui/` subdirs). Same sparse constraint fired: "outside your sparse-checkout definition, so will not be updated in the index." The rename-sweep aborted the whole sync script, so the Item 6 reorg + Item 5 doc changes didn't propagate to rel-820 / rel-830 / rel-840 on that push. (rel-800 was excluded from Items 5+6 by manifest design.)

**Root cause (confirmed via run 35816164197 log analysis):** `actions/checkout@v7`'s post-restore step calls `git sparse-checkout disable`, but the disable evidently doesn't invalidate the `.git/info/sparse-checkout` file completely for subsequent operations. Git commands that consult that file (`git rm`, `git add`, `git checkout master -- <path>` for new paths in some conditions) still see the residual pattern and refuse to touch paths outside it. Empirically flaky -- run 35816248725 (fired on the docs-sweep merge between the two fixes) happened to have all four cells succeed at the actual sync work (only the "Post Mint App token" cleanup step failed), and the sync PRs #14200 (rel-840, merged) + #14201 (rel-830, later merged) + #14202 (rel-820, later merged) opened correctly with the Item 5+6 content -- so the failure mode isn't 100% deterministic across `path`-shared re-checkouts.

**Fix arc (two PRs):**

1. **openemr/openemr#14199 (first attempt, correct pattern, wrong composition):** moved the composite-action checkout to its own `path: master-composite` subdir with `sparse-checkout: .github/actions/generate-app-token` still set. Intent was to isolate the sparse config in `master-composite/.git/info/sparse-checkout` so it physically couldn't touch the rel-branch tree at `./`. But `actions/checkout@v7`'s `path: <subdir>` + non-cone-mode `sparse-checkout: <pattern>` don't compose as expected: the sparse config gets written and the checkout step reports success, but the file listed in the pattern doesn't end up at `<subdir>/<pattern>/action.yml`. The Mint App token step then failed with "Can't find 'action.yml' under `/master-composite/.github/actions/generate-app-token`" on the fix-merge sync run (35816164197). Added a regression canary step (`git sparse-checkout list` post-rel-checkout; fails with a descriptive error if non-empty) which stays in place.

2. **openemr/openemr#14203 (real fix):** dropped `sparse-checkout` entirely from the composite-action checkout. `path: master-composite` remains, plus a `ref: master` pin (Rabbit-caught) that makes the master-authoritative intent explicit and protects against workflow_dispatch fired from a non-master ref. A full shallow clone into `master-composite/` is a few seconds of runner time; the sparse-config surface is eliminated at the source rather than worked around; the composite action file lands at the expected path. Followed the pattern already used across `branch-cut-automation.yml` / `patch-prep-automation.yml` / `release-amendment.yml` (`path: master-checkout` / `path: rel-checkout`, no sparse-checkout).

**Recovery for the failing sync PRs:** the two intermediate PRs (#14201 rel-830, #14202 rel-820) that opened during the flaky success window merged after re-running their flaky acceptance checks (unrelated Bb-shape UI-test + api-enable POST-then-verify timing flakes). rel-840's PR #14200 auto-landed with the same flaky-then-passing pattern. All three rel branches now carry Item 5+6.

**Systemic lessons:**

- **Same-path multi-checkout with sparse-checkout is unsafe on actions/checkout@v7.** When a workflow needs two checkouts in one job and one of them wants a partial tree, give each checkout its own `path: <subdir>`. Don't rely on `actions/checkout` to clear inherited sparse config on a re-checkout at the same path -- the disable command only partially works and the residual state leaks in ways that surface far downstream (peter-evans, sync-script git ops, other consumers).
- **`path: <subdir>` + `sparse-checkout: <pattern>` don't compose in v7.** If you need `path:`, do a full shallow clone; the runtime cost is negligible and it eliminates the composition surface.
- **Regression canaries at layer boundaries pay off.** The `git sparse-checkout list` guard added in #14199 (retained through the final design) fires within seconds of any future re-introduction of the leak, instead of surfacing hours later as a misleading downstream failure (empty sync PR, rename-sweep abort). Same shape as G43's "make gate independent from `dry_run`" and G37's preflight-gate philosophy: assert the invariant at the layer that's actually affected.

**Fix-arc extension (2026-09-23, post-original-G48):** #14199 + #14203 (composite-isolation via `path: master-composite`) eliminated the sparse leak but introduced a cosmetic post-cleanup failure. `actions/checkout@v7` at the default path runs its OWN `Deleting the contents of '<workspace>'` at setup, independent of the `clean: true/false` flag -- it wipes `master-composite/` before the composite action's post-phase can reload its `action.yml` for token revocation. Every sync run since #14203 marked jobs as `failure` at the Post Mint App token step even though actual sync work succeeded, firing spurious "Run failed" emails per trigger. #14216 tried `clean: false` on the rel-branch checkout -- didn't help because the workspace-deletion isn't gated on `clean:`. **Final resolution (openemr/openemr#14226): rewrite to a single-checkout pattern.** Since Phase 10b propagated `generate-app-token` to every rel branch (including rel-800) and byte-identical sync keeps that copy in step with master's, use the rel-branch's own composite at `./.github/actions/generate-app-token` after the (single) checkout. Master-authoritative-by-construction, no `master-composite/` subdir, no wipe surface, no post-cleanup path-not-found. The sparse-checkout canary is retained as defense-in-depth against any future workflow edit re-introducing the leak pattern.

**Additional systemic lesson from the extended fix arc:** `actions/checkout@v7` at the default path wipes the workspace at setup even when the caller expects existing content to survive. Any workflow that populates a workspace-level directory before an unrelated `actions/checkout` at the same path will lose it -- and `clean: false` doesn't help because the wipe isn't gated on `clean:`. Use a distinct `path: <subdir>` for the second checkout OR (better, when possible) restructure to a single checkout. The composite-isolation pattern the middle-chapter fix reached for works for the sparse leak concern but stumbles when the isolated dir needs to survive a co-located re-checkout.

### G49 — `docker-release-orchestrator.yml` fan-out hardcoded release-mode treatment, freezing `:dev`/`:next`/`:8.5.0` for 13 days during between-cycles *(SHIPPED 2026-10-06)*

**STATUS: SHIPPED 2026-10-06.** G49 is an incomplete-coverage sibling to the Item 4 followup (openemr/openemr#14215, 2026-09-23) that landed the `require_upgrade_cell` guardrail. The guardrail flipped `acceptance-docker.yml`'s silent-skip to loud-fail for release-mode callers, matching the design intent that between-cycles state is brief (patch-prep PRs strip `next` from master within days). Of the three release-mode callers that got the flag set to `true` -- `release-prep.yml`, `docker-build-release.yml`'s acceptance-gate `workflow_call`, `docker-acceptance-only.yml`'s recovery `workflow_call` -- the second one is also called indirectly by `docker-release-orchestrator.yml`'s daily cron (06:00 UTC `schedule`), not just by real ship moments. The orchestrator's master-row dispatch hits the same release-mode gate as a real ship, so between-cycles turned into "every daily run loud-fails, no `:dev`/`:next`/`:8.5.0` publish happens."

**Observed window:** 8.4.1 shipped 2026-09-20, finalize-time `PostReleaseTargetsMutator` added `next` back to master's row (`docker_tags: 8.5.0,dev,next`). First orchestrator run after #14215 landed was 2026-09-24; the gate's criterion-2 check (`detect-upgrade-cell-skip.sh`: `to_tag` revision=master AND master carries `next`) fired, `require_upgrade_cell=true` upgraded that to loud-fail, docker-build-release.yml exit 1. Daily reproduction through 2026-10-06. No patch-prep PR for 8.4.2 fired in that window (would have called `PatchPrepReleaseTargetsMutator::stripNextFromMasterRow` — G39's fix — and unblocked publishes immediately), no rel-850 branch-cut either, so master's row sat holding `next` for 13 days with the registry's `openemr/openemr:dev`, `:next`, `:8.5.0` tags frozen at the Sep 23 digest the whole time.

**Diagnostic signal:** `rel-840` row (`docker_tags: 8.4.1,latest`) kept publishing cleanly daily -- `latest` moved on 2026-10-05 to a fresh digest -- which ruled out "the orchestrator stopped firing" or "the acceptance gate is universally broken." `rel-820` + `rel-830` were also loud-failing but for an unrelated upstream-mock reason, which obscured the pattern until the `openemr/openemr:flex` story (`docker/development-easy` compose pin at `c9d9b010…` for 18 days despite daily nightly `Flex 3.24 Dockers Build` success) made the content-addressed-dedup-ruled-out angle inescapable.

**Fix: single-sourced predicate across both consumers.** G49 extracts the criterion-2 "is master's row carrying `next`" awk+grep check from `detect-upgrade-cell-skip.sh` into `.github/scripts/lib/release-targets-queries.sh::master_row_carries_next` and plumbs the orchestrator's compute-matrix step through it:

1. **Lib** (`.github/scripts/lib/release-targets-queries.sh`): pure predicate function, exit 0 (yes) / 1 (no) / 2 (bad input). No side effects, no stdout, no `$GITHUB_OUTPUT` writes. Callers interpret the exit code and own their narration (skip-reason heredoc, step-summary line, dispatch flag).
2. **Refactor** (`.github/scripts/detect-upgrade-cell-skip.sh`): replaces the inline awk+grep at criterion 2 body with `source` of the lib + `master_row_carries_next` call. External behavior unchanged; the pre-existing 18 BATS cases all still pass.
3. **New input** (`.github/workflows/docker-build-release.yml`): `require_upgrade_cell: boolean (default true)` on `workflow_dispatch`, passed through to the inner `acceptance-docker.yml` `workflow_call` where the Item-4-followup guardrail reads it. Default preserves today's hardcoded release-mode treatment for every caller that doesn't pass the flag.
4. **Orchestrator wiring** (`.github/workflows/docker-release-orchestrator.yml`): compute-matrix step grows a sparse-checkout entry for the lib, sources it, calls `master_row_carries_next` against the master-authoritative `release-targets.yml` (orchestrator runs from master only, so the sparse checkout is master's authoritative copy -- no cross-branch fetch needed), and enriches each matrix row with `require_upgrade_cell: true/false`. Non-master rows always get `true`. Master's row flips to `false` only when the predicate fires. Fan-out dispatch grows a `REQUIRE_UPGRADE_CELL_ARGS=()` array that passes `-f require_upgrade_cell=false` only when the enriched value is `false`, following the same "omit on default" pattern as `GATE_ARGS` so branches whose `docker-build-release.yml` predates the input (rel-800) can't be rejected with HTTP 422.
5. **BATS corpus** (`tests/bats/ci-scripts/release-targets-queries/`): 20 cases on the predicate. Positive: master carries `next` in various list positions (first, last, middle, alone, with/without surrounding spaces), master carries `next` even if another rel row also does. Negative wall (the regression protection): master carries `dev` only, master carries `next-dev` / `nothing-next` / `nextbuild` / `prenext` (word-boundary false-match protection), master row missing `docker_tags` entirely (scope-close protection -- naive patterns leak into next row's tags), no master row at all, master has `dev` while rel-XXX row carries `next` (correct active-dev-cycle state). Bad-shape: unreadable path, empty-string arg, missing arg, directory path. The negative wall is load-bearing: a false positive here silently stands down the release-mode guardrail on a day it should fire, so this is the test corpus that prevents future predicate changes from drifting into that failure mode without a visible test flip.

**Signal single-sourcing is the architectural win.** Both `acceptance-docker.yml`'s criterion-2 gate (via `detect-upgrade-cell-skip.sh`) and `docker-release-orchestrator.yml`'s per-row flag read the same `master_row_carries_next`. A future contract change -- wider match pattern, different anchor rule, different row-identity concept -- propagates to both call sites at once; false-positive and false-negative behavior cannot drift between them. The lib file is byte-identical-synced with the same `exclude-branches: [rel-800]` as its first caller (G45/G47 pattern); `release-targets.yml` itself remains master-authoritative and is NOT in the manifest, which is why rel-branch callers of `detect-upgrade-cell-skip.sh` must fetch master's copy explicitly (`acceptance-docker.yml:604-617` has the `git show origin/master:…` pattern) -- the orchestrator skips that dance because it only runs from master.

**Why G49 is a gap entry and not just a plan-doc Item 4 followup:** this hit production and froze three production tags for 13 days. #14215 shipped the correct behavior for the three invocation shapes it enumerated; the orchestrator's daily-cron shape was absent from that enumeration because it dispatches `docker-build-release.yml` by `gh workflow run` rather than by `workflow_call`, so the call-site search didn't surface it. Same category as G44 (patch-prep row-template missing `gate_with_acceptance: true`) and G45 (preflight script missing from byte-identical manifest) -- gaps that are visible-in-hindsight once you widen the search from "the caller surface at the time" to "every current caller including the ones that invoke indirectly."

**Systemic lessons:**

- **A guardrail is only as complete as its caller census.** When adding a release-mode-only flag, enumerate every caller including indirect ones. For `docker-build-release.yml` specifically, the orchestrator's `gh workflow run` is just as much a caller as any `workflow_call`. The three callers #14215 wired (`release-prep`, build-release acceptance-gate, acceptance-only recovery) were the direct `workflow_call` surface; the orchestrator fan-out was the fourth. A grep for `docker-build-release.yml` or `gh workflow run docker-build-release.yml` across `.github/workflows/` catches both call shapes.
- **Default-true inputs mask the gap.** `docker-build-release.yml`'s new `require_upgrade_cell` defaults to `true` to preserve today's behavior for every caller that doesn't pass it explicitly. That's correct backward compatibility -- but it also means a workflow that was "always loud-fail hardcoded" and a workflow that "omits the flag entirely" look identical from the receiving side. The orchestrator (and any future caller that wants tolerant-skip) must positively assert `false`; omission is "give me release-mode behavior." Document that semantic at every call site that reasons about it.
- **False-positive negative tests are mandatory, not optional, for guardrail predicates.** Positive tests prove the signal fires when it should; negative tests prove it doesn't fire when it shouldn't. For a guardrail that governs "ship vs. don't ship," a false positive silently stands down the guardrail on a day it should fire -- which is strictly worse than a false negative (ships blocked but visible). G49's BATS corpus has 14 negative cases to 6 positives for exactly this reason; keep that ratio inverted when adding new predicates.
- **The symptom took three artifacts to be diagnosable.** `:latest` moved fine (rel-840 ships cleanly), `:flex` moved fine on days the Flex 3.24 build produced a new digest (content-addressed dedup accounted for the gaps), `:dev`/`:next`/`:8.5.0` sat still for 13 days. Looking at any ONE of the three in isolation would surface a plausible but wrong hypothesis (`:flex` → "nightly builds are no-op content-wise", `:latest` → "patch cadence is slow", `:dev` → "release cadence is slow"). All three together pointed at a shared gate-level failure that only hit the master-authored rows. Diagnosis improves with more comparators.

### G50 — `acceptance-docker.yml` upgrade cell defaulted `from_tag=latest`, breaking rel-820/rel-830 since 2026-09-18 and weakening rel-840's signal to a degenerate self-upgrade *(SHIPPED 2026-10-06)*

**STATUS: SHIPPED 2026-10-06.** G50 is a sibling to G49 — surfaced during the same diagnostic that broke the orchestrator's between-cycles freeze. While G49 was master's row loud-failing on criterion 2 of `detect-upgrade-cell-skip.sh`, G50 was two OTHER rows (rel-820 shipping `8.2.0`, rel-830 shipping `8.3.0`) failing their orchestrator-dispatched acceptance gates for a different reason: the upgrade cell's `from_tag` defaulted to the literal string `'latest'`, which currently resolves to rel-840's build (`v8_4_1` OCI revision, `8.4.1`). The cell was therefore attempting:

- rel-820: boot `8.4.1`, swap to `8.2.0`-shaped image, DB stays at `8.4.1` (no DB-downgrade machinery exists), code advances to `8.2.0`, `/api/version` returns `8.4.1`, test expects `8.2.0` → **loud failure** with `/apis/default/api/version returned version '8.4.1' does not match expected '8.2.0'`.
- rel-830: same shape (`8.4.1 → 8.3.0`, downgrade).
- rel-840: `from=latest=8.4.1 → to=self=8.4.1`, degenerate self-upgrade. Vacuously passes — the "upgrade" is a no-op reinstall, DB stays at `8.4.1`, test expects `8.4.1`, assertion matches. **Weak signal**: the upgrade machinery (fsupgrade-N + docker-version bump + sql_upgrade.php) is never exercised; passing proves only that boot-stop-boot works.

**Trigger event:** rel-840 took `latest` on 2026-09-18 (`PostReleaseTargetsMutator` + G41 fix). Before that, `latest` was on rel-820 (which shipped it), so rel-820's upgrade cell was itself a degenerate self-upgrade (vacuous pass, same as rel-840 today). Once `latest` moved to rel-840, every rel below it got the downgrade shape. Observed failing on every scheduled + dispatched run from 2026-09-19 through 2026-10-06, masked initially by G49's noisier master-row failures.

**Why the rel-840 degenerate-pass was invisible for so long:** The acceptance gate reports "upgrade cell PASS" when the test suite exits 0, regardless of whether the test actually exercised the upgrade machinery. A degenerate self-upgrade satisfies the version-check assertion vacuously; the business + api-enabled tests still run against the "upgraded" (= reinstalled) artifact, so the broader signal (does the app work after boot-stop-boot) isn't completely absent. But the specific signal the cell was designed to produce — "does the DB-upgrade path from a prior shipped version complete cleanly" — was never tested on rel-840 while it held `latest`.

**Fix: port `derive_from_version` from the package side (openemr/openemr#13573) to the docker side as a shared lib.**

1. **New lib** `.github/scripts/lib/derive-from-version.sh` with `derive_from_version_sql_candidates(checkout_dir, [exclude_version])`. Pure function: enumerates `<checkout_dir>/sql/*-to-*_upgrade.sql` filenames, extracts each "from" segment, filters to strict `X.Y.Z` shape, de-duplicates, sorts ascending by semver, emits as newline-separated list. Optional exclude-version argument for the recovery-mode "to-equals-max" case. Returns rc=1 with actionable `::error::` on missing/empty `sql/` or no well-formed filenames.
2. **Refactor** `.github/scripts/detect-acceptance-mode.sh` (package side) to source the lib and call `derive_from_version_sql_candidates` for the sql-side signal. Keeps its own `fetch_shipped_versions` + manifest-intersect + exclude-after-intersect wrapper so the package side's "tarball must exist on GitHub Releases" guarantee stays intact. External behavior preserved: all 36 pre-existing BATS cases pass unchanged (the refactor adds a `derive_from_version:` echo mirroring the historical error prefix so BATS asserts don't need updating).
3. **New step** in `acceptance-docker.yml`'s `detect-mode` job: `resolve-from-tag` sources the lib, honors an explicit `inputs.from_tag` as an operator override, otherwise derives from the checkout and emits the max candidate as `needs.detect-mode.outputs.from_tag`. The acceptance matrix (`fresh-install-from` + `upgrade` scenarios + `FROM_TAG` env) consumes the resolved value instead of the pre-fix `inputs.from_tag || 'latest'` fallback.
4. **Input default change**: `inputs.from_tag` default was `'latest'`, now `''` (empty-means-derive). Operators who genuinely want the pre-fix `latest` behavior pass `-f from_tag=latest` explicitly. Direct-pull overrides (any tag string) continue to work unchanged.
5. **BATS corpus** at `tests/bats/ci-scripts/derive-from-version/`: 23 cases. 10 positive (each release-cycle shape explicitly covered — rel-820, rel-830, rel-840, master-active-cycle, master-between-cycles, single-candidate, dupes, semver-sort-regression, distractor-sql-files-ignored). 5 exclude-version cases (max, middle, non-existent, only-candidate-fail-loud, empty-string-no-op). 8 negative-wall (missing `sql/`, missing checkout dir, empty `sql/`, non-upgrade files, malformed `X_Y_Z-to-A_B_C` shape, mix of valid+malformed, no-args-defaults-to-cwd, checkout-is-a-file). Ratio weighted toward negative because the primary failure mode to prevent is **upgrade cell skip when it should run** — a false "no derivation possible" result would cause the acceptance gate to skip or hard-fail an otherwise-valid upgrade test on a PR-triggered rel-branch dispatch, which is exactly the invariant that must not break.

**Why sql-only on docker, no manifest intersect:** Docker Hub carries pre-production tags alongside shipped releases (`openemr/openemr:8.5.0` currently points at master's dev build), so a manifest intersect wouldn't correctly distinguish them. In the rare case where a derived version was never actually published (branch cut but never shipped), the downstream `docker pull openemr/openemr:<version>` in the acceptance cell's boot step fails loud naming the exact tag — no silent skip. The "nothing-breaks-on-unreleased-version" invariant depends on that loud-pull-fail; the lib header documents it and the design intentionally accepts "sql derivation may pick a version that wasn't ever shipped" as a known imperfection in the ultra-rare case (openemr's current practice makes this effectively impossible — every rel branch cut is published).

**Signal single-sourcing (part 2, after G49's master_row_carries_next).** Both derive consumers (package via `detect-acceptance-mode.sh::derive_from_version`, docker via `acceptance-docker.yml::resolve-from-tag`) now read `derive_from_version_sql_candidates` from the shared lib. The sql-side enumeration is one implementation; package layers manifest-intersect + exclude on top; docker uses the raw result. Same lib, two legitimate different wrappings — no duplicated enumeration logic, no risk that a future filename-convention change (unlikely but possible) would silently break only one of the two paths.

**Systemic lessons:**

- **A "ship-time" default that becomes wrong on cycle rotation is harder to notice than a hardcoded wrong value.** `from_tag=latest` was correct when `latest` was pinned to the rel branch under test (rel-820 shipping `latest` from 2026-07-30 through 2026-09-18). Once rotation moved `latest` to a newer rel (rel-840, 2026-09-18), the default silently became wrong for every older rel. There's no CI check "does `from_tag` resolve to a version compatible with to_tag" because the matrix was authored when such a check wasn't needed. **Design implication: when a workflow-level default references a floating tag or any value that varies by cycle state, add a validator step that cross-checks the resolved value against the row's own identity.** The new `resolve-from-tag` step is effectively that check: it refuses to default to a floating tag at all, deriving a cycle-stable value from the row's own checkout instead.
- **"Degenerate pass" tests are more dangerous than loud failures.** rel-840's self-upgrade silently masked a real signal gap for 20 days (2026-09-18 → 2026-10-06); rel-820/830's loud failures were visible every day. The loud failures were the operator-forcing-function that surfaced the whole class of problem. Prefer tests that fail-loud-on-nothing-happening to tests that pass-when-nothing-happens.
- **Port the known-working pattern across cousin workflows.** The package side had already solved this exact signal (openemr/openemr#13573, 2026-07) via `derive_from_version` + manifest intersect. The docker side didn't inherit the pattern because the two workflows were authored at different times by different review cycles. Same category of oversight as G49 (require_upgrade_cell shipped on 3 callers, missed the orchestrator). **Design implication: when adding a workflow-level mechanism, grep for every cousin workflow that could use it before marking the item shipped.** The acceptance-package.yml `from_version` derivation would have been one grep for `derive_from_version` away.
- **PR-triggered dispatches on rel branches during release cycles were the critical invariant to preserve.** Every rel-XXX during an active release cycle produces PRs (patch-prep, release-prep, release-finalize, dependency bumps, backports) that fire `acceptance-docker.yml` via the pull_request trigger. Each of those runs MUST exercise the upgrade cell with a legitimate from-version → the row's own version, because that's the signal "did this PR break the shipped-user upgrade path." Pre-fix, rel-820/rel-830 PRs loud-failed on the downgrade; rel-840 PRs vacuously passed on the self-upgrade. Post-fix, every PR exercises the real upgrade path. The BATS corpus explicitly covers each per-row shape (rel-820, rel-830, rel-840, master-active-cycle, master-between-cycles) so future refactors to the derivation can't silently flip any row's PR dispatch from "real upgrade test" to "no test."

### G51 — `AppointmentPersistenceAcceptanceTest` flake surfaced sibling opener-chain bug to #14325, plus no on-failure diagnostic capture across acceptance suite  *(SHIPPED 2026-10-09)*

**STATUS: SHIPPED 2026-10-09.** G51 is partially a sibling-bug followup to the Oct 1 openemr/openemr#14325 fix and partially a diagnostic-infrastructure gap closure. Investigating `AppointmentPersistenceAcceptanceTest::testSeedsAndFlowBoardShowsAppointmentInPostInstall`'s flake pattern surfaced both halves.

**Observed:** ~1-2 failures per day across both acceptance workflows, accounting for roughly half of all docker-side acceptance failures. Error signature: `Facebook\WebDriver\Exception\TimeoutException` (no message) from `WebDriverWait.php:71`, stack trace pointing at `UiSeedingTrait.php:1397` (the `invisibilityOfElementLocated` wait after `createCalendarEvent`'s Save click). Confirmed instances on both pre-#14325 commits (expected — #14325 was the fix) AND post-#14325 commits (`master` 2026-10-08, `ci-docker-accept-from-version-per-row` 2026-10-07), meaning #14325 was partial.

**Half 1 — sibling opener-chain bug in find_appt_popup.php (#14325 twin):** `interface/main/calendar/find_appt_popup.php:486-505` contains three confirm branches (holiday, provider-not-available, slot-already-used) with the same unguarded shape #14325 patched on `add_edit_event.php`:

```javascript
if (confirm('...')) {
    opener.top.restoreSession();
    opener.document.forms[0].submit();
    dlgclose();  // only fires if nothing above threw
}
```

The `opener` reference here comes through `include_opener.js:21-24`'s fallback: `if (!opener) opener = top.get_opener(window.name)`. That fallback runs at the iframe's include_opener.js **load time** -- which races with `dialog.js:678`'s `top.set_opener(winname, window)` in the parent frame. The two run in independent script contexts (parent frame vs iframe JS execution); the iframe can parse its include_opener.js *before* the parent's set_opener call completes in some scheduling windows, leaving `opener` undefined in the iframe. Any one of the three member accesses in the confirm branch then throws, `dlgclose()` never fires, the modalframe stays open, and the acceptance harness times out on `invisibilityOfElementLocated`. This file hasn't changed since 2017-2019 -- the race has existed forever but only showed up as a tolerable flake until the acceptance harness started asserting against it in July 2026.

**Fix:** apply the #14325 pattern (try/catch + always-dlgclose + robust opener resolution). All three branches share a `$submitParentJs` heredoc that wraps the restore + submit chain in try/catch and resolves the parent window via `(opener && opener.document) ? opener : top.get_opener(window.name)` -- re-resolving at use-time instead of load-time avoids the race regardless of which script ran first. `dlgclose()` always fires. The alert-only branches (ACL-less read-only path, no form submission) stay unchanged.

**Half 2 — no on-failure diagnostic capture across acceptance suite.** The flake surfaced an infrastructure gap: `PantherAcceptanceTestCase` had `tearDown()` quit-the-client discipline but no `onNotSuccessfulTest()` hook. When a test timed out, the only signal was the `TimeoutException` stack trace -- not enough to tell whether `dlgclose()` actually fired, whether the save response arrived, whether a native dialog ate the save click, or whether an entirely different browser-side error fired. Every re-investigation of this flake over the past six weeks started from scratch because the previous failure left no reproducible evidence.

**Fix:** `PantherAcceptanceTestCase::onNotSuccessfulTest()` override captures four artifacts to `tmp/acceptance-failure-artifacts/<class>__<method>/`:
- `screenshot.png` — `Client::takeScreenshot`
- `page-source.html` — `Client::getPageSource`
- `browser-console.json` — `WebDriver::manage()->getLog('browser')` (JS errors from an opener-chain throw land here with file:line, so the exact throw path next time this flake class fires becomes obvious)
- `context.txt` — URL, title, exception shape, stack trace, timestamp

Each capture isolated in its own `catch (WebDriverException | \JsonException)` so a dead WebDriver session can't block the others. Hook always re-throws the original `Throwable` so PHPUnit sees the real failure unmasked. Both `acceptance-docker.yml` and `acceptance-package.yml` grew an `actions/upload-artifact@v7` step with `if: ${{ !cancelled() && failure() && hashFiles('tmp/acceptance-failure-artifacts/**') != '' }}` -- same pattern `test.yml` uses for e2e's selenium-videos upload. Hash check avoids a warning + spurious empty artifact when the failure happened before any Panther client was alive (compose boot timeout, chromedriver install fail) and the hook never ran.

**Why screenshot + DOM + console instead of video:** `.github/actions/setup-chromedriver-multiarch` wires acceptance to host-level Chrome + ChromeDriver, not a selenium grid service -- so e2e's `selenium/video` sidecar pattern doesn't drop in cleanly (that sidecar needs a grid container to attach to via `DISPLAY_CONTAINER_NAME: selenium`). For this specific flake class (single-moment wait timeout, not time-sequence state transitions), the signal density of a screenshot + DOM + console log AT the moment of failure beats a 30-second video of a mostly-static modal. The browser console log is the critical new signal: it names the exact throwing script location + line.

**Systemic lessons:**

- **Code bugs that only surface via acceptance tests predate the acceptance tests themselves.** The find_appt_popup.php code hasn't changed since 2017-2019. The race has existed since then. The ONLY thing that changed in 2026 is that AppointmentPersistenceAcceptanceTest started asserting on the modal-close completion -- which exposed the latent race. **Design implication: when adding an acceptance test that drives a legacy UI path, expect to find latent races in the UI code it exercises.** Those races aren't regressions caused by the test; they're bugs the test is now newly surfacing. Treat them as test-side wins (previously-silent-breakage is now loud-breakage) and fix the UI code, not the test.
- **Partial fixes to a bug class should audit for sibling instances.** openemr/openemr#14325 patched `add_edit_event.php`'s response-path unguarded-opener-chain. The sibling in `find_appt_popup.php` was a `grep -rn 'opener\.top\.restoreSession' interface/` away. **Design implication: when the fix is "wrap the opener chain in try/catch so dlgclose() always fires," grep for every unguarded opener-chain in interface/ at the time of the fix.** G51 would have been part of #14325 with a 60-second grep.
- **Failure diagnostics are infrastructure, not per-test polish.** The e2e side had `UserAddTrait::captureForceRefreshDiagnostics` for one specific force-refresh failure mode. The acceptance side had nothing. Both suites use Panther; both suites deserve the same baseline capture surface. **Design implication: when adopting a test framework for a new suite, port the diagnostic infrastructure alongside the framework.** The acceptance suite was authored July-September 2026 and hit its first flake months later with no capture infrastructure in place; retrofitting now was a 150-line method on the base class, trivial to have included at authoring time.
- **"Degenerate pass" tests mask flakes until a test with a real assertion fires alongside them.** AppointmentPersistence specifically asserts that an appointment persists through install → upgrade. Earlier acceptance tests mostly checked that pages rendered without errors; a modal that fails to close silently (login still works, pages still render) could pass. Only the persist assertion catches "DB write didn't happen because modal save didn't propagate." **Design implication: audit the assertion density of each acceptance test. If a test only asserts "page rendered," it's a smoke test, not an acceptance test. Real acceptance signal requires post-condition assertions on persisted state.**

### G52 — Duplicate Clinicians `write` ACL since PR #8087 (8.2.0) made the 8.5.0 ACL upgrade print an ERROR line, failing `wizard-upgrade` acceptance on every `tools/release/**` PR  *(SHIPPED 2026-10-19)*

**STATUS: SHIPPED 2026-10-19** as openemr/openemr#14707 (resolves issue openemr/openemr#14706). Latent install-state bug from openemr/openemr#8087 (shipped in 8.2.0) that gave the Clinicians group two `write` ACLs instead of one. Dormant across 8.2.0 / 8.3.0 / 8.4.0 / 8.4.1 — surfaced only when 8.5.0's new ACL upgrade block tried to modify the single-ACL-shaped target. The post-upgrade acceptance assertion's `::error::` output and in-script comment both reference the issue (#14706) rather than the fix PR (#14707) because the error is operator-facing — it points readers at the bug report that explains the state they're seeing.

**Trigger event:** 8.5.0's upgrade block in `acl_upgrade.php` reads "the" Clinicians `write` ACL and modifies it; with two ACLs present the second returns ambiguous results and the block prints an `ERROR` line (no non-zero exit). CI-silent until the package `wizard-upgrade` cell happens to compare post-upgrade DB state against an expected invariant — which previously no cell did for ACLs. Pre-fix, every PR that touched `tools/release/**` (which flips `detect-acceptance-mode.sh` to `build_locally=true` and pulls `upgrade` + `wizard-upgrade` into the matrix) couldn't go green on the tarball matrix without an admin override — openemr/openemr#14487 was the motivating example.

**Fix shape:**

- **New installs** get a single Clinicians `write` ACL carrying the merged object list (`library/classes/Installer.class.php`).
- **Existing installs** get the duplicates merged by `src/Common/Acl/DuplicateAclMerger.php` invoked at the top of `acl_upgrade.php` before any version block runs. Idempotent (no `$v_acl` bump; merges on every upgrade and is a no-op when there are no duplicates). A duplicate that differs in anything beyond its objects + note (another group, disabled, etc.) is left alone — conservative to avoid clobbering installer-local customizations.
- **Isolated tests** for the merger + the installer. The installer test was authored to fail on master pre-fix, so the regression-vs-fix story reads from a single `git log` without diff-reading.
- **Post-upgrade acceptance assertion** in `tests/Acceptance/bin/upgrade-package.sh` (Phase 4h in `artifact-acceptance-testing-plan.md`): asserts exactly one Clinicians `write` ACL remains, holding both `patients/med` and `patients/appt` (one object from each half of the old pair). Guarded by a `test -f .../src/Common/Acl/DuplicateAclMerger.php` probe on the TO package so shipped targets predating the merger skip cleanly.

**Systemic lessons:**

- **An install-state bug that only breaks a specific future upgrade block is invisible until that block ships.** PR #8087 landed in 8.2.0; the duplicate ACLs sat on every install for four release cycles (8.2.0 → 8.4.1) before 8.5.0's ACL upgrade block tripped on them. No existing test exercised the "fresh install → run `acl_upgrade.php` → observe ACL state" path end-to-end on any shipped-release tarball; the first time anything did was when the Phase 4h assertion was added as part of the fix.
- **An `ERROR` line without a non-zero exit is CI-silent until something downstream fails on it.** `acl_upgrade.php` prints its error and completes. Comparable to G35's `ACCEPTANCE_EXPECTED_VERSION` mismatch (which also only surfaced when something downstream asserted on an expected invariant). The acceptance surface's growing collection of shell-level post-upgrade DB assertions (version-display per #13635, Clinicians-ACL per #14707) is the general-purpose catch for this class. Design implication: **when adding a new upgrade block that modifies a specific DB-state shape, add the matching post-upgrade acceptance assertion in the same PR** — the two-line `test -f` guard lets the assertion stay bounded to targets that ship the fix.
- **Acceptance surfaced a bug the dev stack couldn't.** Dev-checkout tests spin up a fresh DB that doesn't share lineage with any shipped install's ACL state. Only the acceptance tarball matrix boots a shipped-release install and then runs the current branch's `sql_upgrade.php` against it — the only context where a 2026-07-cycle install can meet 2026-10-cycle code. Pattern echoes `artifact-acceptance-testing-plan.md`'s test-coverage philosophy ("validating that the shipped artifact behaves the same" — acceptance-side).

### G53 — Docker acceptance upgrade cell on master-build fails post-cut: `check_schema_upgrade`'s `$v_database`-only gate + sql-derived FROM pointing at symmetric-scaffolded floating pre-release  *(SHIPPED 2026-11-13 via G56 / openemr/openemr#15261)*

**STATUS: SHIPPED 2026-11-13 via G56 (openemr/openemr#15261).** Original 2026-10-27 forensic in this entry traced the symptom to `BranchCutSqlUpgradeMutator`'s empty-stub seed and proposed a terminal `UPDATE version SET …` in the stub as the fix. **That diagnosis was wrong.** The actual mechanism was traced through the docker entrypoint's container-log output on the failing run (`40280527001`), which shows `[TIMING] Step 3-UpgradeCheck: 0.0s elapsed` — meaning neither `fsupgrade-N.sh` nor `sql_upgrade.php` ever ran. sql_upgrade.php's `$versionService->update()` at `sql_upgrade.php:569` isn't the issue — the entrypoint's decision engine decided no upgrade was needed and skipped everything.

**Revised root cause:** the docker entrypoint's `check_upgrade` → `check_schema_upgrade` chain in `docker/release/openemr.sh:502-575` makes its "upgrade needed?" decision from exactly two signals:

1. docker-version delta (image vs volume) → triggers `fsupgrade-N.sh` walk
2. `$v_database` delta (version.php vs DB `version` row) → triggers `sql_upgrade.php` via `upgrade_site_schema` (added by #13905 to catch mid-cycle schema drift the docker-version marker misses)

When BOTH signals are zero-delta, the entrypoint correctly no-ops. But version.php's `v_major`/`v_minor`/`v_patch` can move INDEPENDENTLY of `$v_database` — the branch-cut mutator bumps `v_minor` immediately but `$v_database` only moves when a real schema migration lands. During the window between branch-cut-master and the first schema-bumping migration on master, the DB `version` row never gets updated to reflect version.php's new target.

**The second half of the mechanism** is the FROM selection. The pre-fix docker-side derivation (introduced in G50 to replace the earlier `from_tag=latest` flaw) used sql-latest-candidate: the max from-side version in `sql/<prior>-to-<new>_upgrade.sql`. On master during active-dev-cycle, that resolves to `8.5.0` (= rel-850's current dev target). Docker Hub's `openemr/openemr:8.5.0` during active-dev-cycle is the floating pre-release built from rel-850's TIP — which at cut time was byte-identical-scaffolded with master (same docker-version=16, same `$v_database=555`, same `fsupgrade-16.sh`). So the upgrade cell's FROM ended up being the SAME image class as TO, with the only delta being the cosmetic `v_minor` 5→6 bump — not enough for the entrypoint's decision engine to notice.

On 2026-10-26 06:33 UTC:

| | FROM (rel-850 TIP @ `a10ebfa8d3` served via `:8.5.0` floating tag) | TO (master build @ `1b480ab113`, right after cut) |
|---|---|---|
| docker-version | 16 | 16 |
| `$v_database` | 555 | 555 |
| version.php `v_minor` | 5 | 6 |

Entrypoint: both signal-pairs at zero delta → no fsupgrade, no sql_upgrade. DB `v_major.v_minor.v_patch` stayed at `8.5.0` (install-time from the FROM image). Phase 7c's `/apis/default/api/version` assertion expected 8.6.0 → FAIL.

**Why rel-850's own acceptance cell was unaffected:** rel-850's ship-time test is `8.4.1 → rel-850-build`. Docker Hub `:8.4.1` is the immutable shipped image (docker-version=15). Real delta vs rel-850-build's docker-version=16 → `fsupgrade-16.sh` runs → `sql_upgrade.php --from=8.4.1` applies real content from `8_4_1-to-8_5_0_upgrade.sql` → `$versionService->update()` bumps DB to 8.5.0. Passes.

**Why `check_schema_upgrade` couldn't have fixed this directly:** even once real migrations landed on master (10-29+), `check_schema_upgrade` would have fired because `$v_database` would then differ between FROM (555) and TO (566+). But in the specific "fresh cycle, no migrations yet" window, both `$v_database` values were identical because the branch-cut mutator seeds a comment-only `sql/8_5_0-to-8_6_0_upgrade.sql` stub (no schema change ⇒ `$v_database` unchanged).

**Why the upgrade-cell skip criteria didn't catch it:** `detect-upgrade-cell-skip.sh` had two criteria: (1) from_tag's OCI revision = master, (2) master row carries `next` in release-targets.yml (between-cycles state). Both are about *master not holding next*. During active-dev-cycle master doesn't hold `next` (rel-850 does), so criterion 2 doesn't fire. There was no criterion covering "symmetric-scaffolded floating pre-release, no real delta to walk."

**Scope of exposure (revised):**

- **Master docker-build-release's acceptance-gate during active-dev-cycle (post-cut, pre-ship of rel-NEW)**: **AFFECTED.** Window = ~2-3 days until either (a) first schema-bumping migration lands on master, OR (b) rel-NEW ships and master reacquires `next`. On 8.5.0 cycle the window was 2026-10-25 → 2026-10-27 18:51 UTC.
- **Master docker-build-release during between-cycles (post-ship of rel-NEW, before next cut)**: **NOT affected** — skip-logic criterion 2 fires, upgrade cell skips tolerantly.
- **rel-NEW's own ship-time acceptance-gate**: **NOT affected** — FROM is immutable prior-shipped version with real docker-version delta.
- **Package side acceptance (both tarball `acceptance-package.yml` + ship-time build-release.yml)**: **NOT affected** — package side invokes `sql_upgrade.php` directly (doesn't go through the entrypoint's `check_upgrade`/`check_schema_upgrade` gate). sql_upgrade.php's foreach loop applies every file whose from-version is ≥ `--from`, regardless of `$v_database` state, and `$versionService->update()` at line 569 unconditionally bumps the DB `version` row. Package side has no coupling to docker-version or `$v_database` matching semantics.

**Earlier mis-diagnosis (preserved for reference):** the original writeup attributed the stall to `sql_upgrade.php` short-circuiting on an empty upgrade file. That was wrong — `SQLUpgradeService::upgradeFromSqlFile` at `src/Services/Utils/SQLUpgradeService.php:223+` loops through file lines, `continue`s on comments and empty lines, returns normally. Comment-only files don't fail or short-circuit anywhere in the sql_upgrade.php flow. The actual stall is at the entrypoint's decision engine (BEFORE sql_upgrade.php gets invoked), not inside it. The container-log trace `[TIMING] Step 3-UpgradeCheck: 0.0s elapsed` is the definitive signal.

**Fix (this PR — landing as G56):** docker-side upgrade-cell FROM derivation moves from sql-latest to fsupgrade-based. `fsupgrade-N.sh`'s `priorOpenemrVersion` encodes the version shipped at docker-version=N-1. On the fast path (the common case: the fsupgrade-named prior is itself shipped), FROM lands exactly at docker-version=TO-1 — the entrypoint's `check_upgrade` sees a single-step docker-version delta and runs one fsupgrade. On the fallback path (fsupgrade-named prior is unshipped — legacy branches with abandoned-cycle scaffolding like rel-820 pointing at 8.1.1), the walk continues to the highest shipped X.Y.Z below the prior, which may be at docker-version<N-1; the entrypoint's fsupgrade loop then traverses every intermediate `fsupgrade-K.sh` (K idempotent via `#IfX` guards), just over a longer chain than N-1→N. Either path gives `check_upgrade` a real docker-version delta — no more "same-docker-version, same-`$v_database`" collapse to no-op. See G56 for the full new-rule design.

**Timing / impact on 8.5.0 ship:** none. Shipped 8.5.0 on 2026-10-27 without this fix; the active-dev-cycle window closed when rel-850 shipped and master reacquired `next` (criterion 2 took over). G56 lands post-ship as a proactive fix for all future minor-cut cycles.

**Cross-check:** container-log output at `tests/acceptance-docker.yml` upgrade cell on run `40280527001` job `121441660482` shows `[TIMING] Step 3-UpgradeCheck: 0.0s elapsed` — the definitive signal that the entrypoint decided "no upgrade needed" in zero seconds without invoking fsupgrade or sql_upgrade. `gh api repos/openemr/openemr/contents/docker-version?ref=rel-850` and `?ref=1b480ab113` both return `16` (confirming the symmetric-scaffolded state at the moment of the fail). Both `version.php` tree-reads for the same SHAs show `$v_database = 555` (confirming the `$v_database` symmetry).

**Systemic lesson:** when an entrypoint's "upgrade needed?" decision has multiple gate signals (`check_upgrade` has two: docker-version delta + `$v_database` delta), test infrastructure that expects downstream effects (DB `v_major.v_minor.v_patch` bump) must ensure the test setup produces a non-zero delta on at least one gate. The pre-G56 sql-derived FROM selection didn't enforce that invariant — it picked whatever was `max(sql-candidates)`, which on master during active-dev happens to collide with the byte-identical-scaffolded floating pre-release. G56's fsupgrade-based rule enforces the invariant by construction (fast path: FROM at docker-version=TO-1; fallback: FROM at docker-version<TO, same guarantee of a non-zero delta). Comparable to G50's lesson about `from_tag=latest` producing downgrade/vacuous shapes on rel branches that don't hold `latest` — the fix pattern is the same: move FROM selection from "max-of-whatever's-around" to "deterministically-step-back-by-at-least-one."

### G54 — `recovery-path-smoketest.yml` locate steps race against GitHub `run_name` resolution, failing even when the dispatched canary runs succeed  *(SHIPPED \<date-TBD>)*

**STATUS: SHIPPED \<date-TBD>.** Originally observed on `smoketest-docker` (2026-10-26, 2026-10-27 consecutive nights). Expanded scope confirmed 2026-11-16 — the sibling `smoketest` tarball job carries the same race (per the 11-10 and 11-15 nightly reds, with identical error signatures to the docker leg). Both legs of `recovery-path-smoketest.yml` affected; fix covers all 6 locate/pre-retry pairs across the two jobs. The 2026-10-27 writeup below predates the fix + contains the root-cause forensic; the followup section at the bottom covers the shipped fix shape.

**Root cause:** the `Locate the dispatched docker-build-release run` step filters `gh run list --workflow docker-build-release.yml --event workflow_dispatch` by `displayTitle contains CANARY_TAG`, with a 12 × 10s = 2-minute poll window. GitHub populates a workflow run's `displayTitle` from the `run-name` expression lazily — on fresh dispatches during busy periods, the title lags behind the run's existence by longer than 2 minutes. The dispatched run exists (visible by databaseId in the baseline-diff), but `displayTitle` is still empty or defaulted to the workflow name, so the `contains(CANARY_TAG)` filter misses it. Locate exits 1, workflow fails.

Observed on two nights:
- 2026-10-26 02:14 UTC — [run 40258082737](https://github.com/openemr/openemr/actions/runs/40258082737), dispatched canary `smoketest-canary-40258082737-20261026021412`
- 2026-10-27 02:14 UTC — [run 40437067324](https://github.com/openemr/openemr/actions/runs/40437067324), dispatched canary `smoketest-canary-40437067324-20261027021231` (dispatched run `40437092684` completed green ~10 min after the smoketest gave up)

In both cases Docker Hub-side cleanup confirmed `HTTP 404` for the canary tag — no tag was ever published, guardrail intact.

**Scope of exposure:**

- **Recovery workflow itself (`acceptance-only.yml` + `docker-acceptance-only.yml`)**: NOT affected. The actual recovery path a maintainer would invoke on a real ship-day failure doesn't go through the smoketest's locate step; the smoketest is the proactive warm-up (G36), not the real recovery path.
- **False G36 "two reds same class" trigger**: AFFECTED. The exact signal G36 was designed to make legible is firing on a race in the smoketest's own plumbing, not on a real recovery-workflow regression. Future operators seeing this pattern will spend investigation cycles on a non-release-blocking plumbing bug until closed.
- **Tarball-side smoketest (`smoketest` job)**: initially believed NOT affected (passed both 2026-10-26/27 nights), but **expanded-scope investigation 2026-11-16 found the tarball leg carries the same race** — the 2026-11-10 and 2026-11-15 nightly reds showed identical error signatures (`::error::build-release.yml dispatch failed after retry` → `::error::Could not locate a NEW build-release run within 2 minutes`). The original 2026-10-27 writeup's claim that "the sibling tarball `smoketest` job's locate uses the baseline-diff pattern" was wrong; both legs used `displayTitle contains <marker>` as the primary filter. Fix scope therefore spans both legs.

**Fix (shipped, this PR):** all 10 locate + pre-retry queries across the two jobs switch from `displayTitle contains <marker>` to the combined pair. The 10 queries break down as: 1 baseline capture + 1 pre-retry + 1 locate for each of the 5 dispatches (tarball build-release, tarball variant-A, tarball variant-B, docker build-release, docker variant-A, docker variant-B) — well, 5 dispatches total × 2 queries (pre-retry + locate) + 2 baseline captures = 12, minus the 2 baseline captures that don't use title filters = 10 affected queries. (Original writeup in this PR body said 6; that missed the 4 tarball-side variant-A/B queries — coderabbit caught the miss.)
- **Primary uniqueness: "databaseId not in baseline".** The pre-dispatch baseline snapshot already captured every pre-existing `workflow_dispatch` run against the target workflow; any ID appearing in a subsequent `gh run list` that's not in that snapshot is definitely new since our dispatch moment. displayTitle-free, so lazy-populate doesn't matter.
- **Belt-and-suspenders: `--created > <PRE_DISPATCH_TS>`.** Each dispatch step captures a timestamp right before the `gh workflow run` call (and persists it via `$GITHUB_ENV` to the downstream locate step). The locate query's `--created=">${TS}"` filter rules out any concurrent workflow_dispatch that started after baseline capture but before our own dispatch -- a vanishingly-rare race on a 02:05 UTC nightly cron, but cheap to defend against.

Per-variant timestamps (TARBALL_DISPATCH_TS / DOCKER_BUILD_DISPATCH_TS / VARIANT_A_DISPATCH_TS / VARIANT_B_DISPATCH_TS) distinguish the four dispatches in a single smoketest run — variant B's dispatch is strictly after variant A's wait completes, so variant B's locate can't misidentify variant A's run (and vice versa, since variant A's locate ran before variant B was dispatched).

Six queries updated, matching the invariant across the two jobs. The docker-acceptance-only variant A/B dispatches previously used a `displayTitle contains CANARY_TAG` + `contains("SKIP-ACCEPTANCE")` double-filter to distinguish variants; the per-variant `--created` timestamp replaces both filters with the same disambiguation guarantee.

**Timing / impact on 8.5.0 ship:** none — the primary 8.5.0 ship already shipped. Shipped as a post-ship cleanup, closing the G36 false-alarm pattern that was adding operator-visible noise to the recovery smoketest's daily signal.

**Systemic lesson:** when a filter condition depends on asynchronously-populated state (GitHub `displayTitle`, `run_name` eval, etc.), prefer a filter that depends on synchronously-populated state (`databaseId`, `--created` timestamp) with a diff-against-pre-dispatch baseline. The baseline capture was already the right primitive; the title-contains filter was an optimization that turned into the actual failure mode when title-population lagged beyond the locate window. The 2026-10-27 writeup's original "port the tarball pattern to docker" recommendation was itself wrong — the tarball pattern had the same bug, just less frequently triggered. The lesson generalizes: when documenting an "A broken, B is the known-good reference" pattern, verify B actually works before recommending the port.

### G55 — `ChangelogMutator` SystemClock-driven dates can leave rel-branch and master with different `## [X.Y.Z] - YYYY-MM-DD` dates when Conductor force-push and Finalize post-tag re-run straddle a UTC day boundary  *(OPEN — discovered 2026-10-28, deferred to post-8.5.0)*

**STATUS: OPEN as of 2026-10-28.** Surfaced while verifying the 8.5.0 release-amendment PRs. Direct read of both branches' CHANGELOGs after the ship but before the amendment showed a one-day drift on the `## [8.5.0]` heading date:

| Branch | CHANGELOG heading |
|---|---|
| `rel-850` | `## [8.5.0] - 2026-10-26` |
| `master` | `## [8.5.0] - 2026-10-27` |

Design intent per `docs/RELEASE_PROCESS.md`: "finalize's post-tag re-run against vNEW produces the master and rel-branch identical CHANGELOG block." That invariant was not met on the 8.5.0 ship.

**Root cause:** `ChangelogMutator` uses `SystemClock` and rewrites the `## [X.Y.Z] - YYYY-MM-DD` heading on every run — at Conductor force-push time (via `release-prep.yml`) and at Finalize post-tag re-run time (via the `finalize` job). The two runs read SystemClock independently, so the dates they produce can differ when the runs span a UTC day boundary.

Observed sequence on the 8.5.0 ship:

1. 2026-10-26 UTC — last `release-prep.yml` fire on rel-850 force-pushed the Conductor PR with `ChangelogMutator`-emitted heading `## [8.5.0] - 2026-10-26`.
2. 2026-10-27 18:00 UTC — operator marked the Conductor PR ready-for-review. No further commits landed on rel-850 between step 1 and this point, so no re-fire of `release-prep.yml` and no regeneration of the heading.
3. 2026-10-27 18:25 UTC — `ship-release.yml` merged the Conductor PR. **Merging doesn't regenerate the CHANGELOG** (by design — hand-edits must survive the final merge). rel-850 therefore landed with `2026-10-26` baked in from the step-1 force-push.
4. 2026-10-27 18:28 UTC — `release-prep.yml`'s `finalize` job ran post-tag, re-executed master-scope mutators against `vNEW`. SystemClock at that moment returned `2026-10-27`, so the Finalize PR's CHANGELOG heading was written as `## [8.5.0] - 2026-10-27`.
5. 2026-10-27 18:51 UTC — Finalize PR merged → master landed with `2026-10-27`.

Pre-condition for the drift: no rel-branch commits land between the last `release-prep.yml` fire and the Conductor merge, AND those two moments span a UTC day boundary. Both conditions were met on 8.5.0.

**Scope of exposure:** every future ship where the rel-branch is quiet for ≥24 hours before the Conductor merge, OR where the operator marks the Conductor ready-for-review and dispatches `ship-release.yml` the following UTC day without a new rel-branch commit intervening. Patch cycles with slow-moving rel-branches late in the cycle are the most likely class to hit this; minor cycles with regular commit activity through the final hour are less likely.

**Impact:** cosmetic data-fidelity drift. Downstream artifacts are unaffected — the GitHub Release's `created_at` reflects the actual tag-creation moment, the annotated tag's commit date reflects the merge-commit timestamp, and Docker Hub tag `last_updated` reflects the publish moment. Only the CHANGELOG heading on the two long-lived branches can disagree about which calendar day the release "shipped."

**Fix options (deferred — not fixing on this PR):**

1. **Finalize job writes the authoritative date to BOTH rel-branch and master.** On post-tag re-run, read the annotated tag object's committer date (immutable, authoritative — tag was created in step 3 above and its date is the single ground-truth moment for "shipped"), then write identical headings on both branches. Requires the finalize job to also force-push a date-correction commit to the rel-branch after the Conductor merge, so the rel-branch's CHANGELOG matches master's. Changes the "Conductor PR's CHANGELOG is the final rel-branch content" assumption, but delivers true identicality.
2. **Conductor merge regenerates the CHANGELOG date in-place pre-merge.** `ship-release.yml`'s Conductor merge step would run `ChangelogMutator` one more time against the branch head before merging, so the merged content always carries the merge-day date. Simpler mechanically but risks overwriting operator CHANGELOG hand-edits made during the final review window — contradicts the "hand-edits must survive after no further rel-branch pushes are expected" design in `RELEASE_PROCESS.md` runbook step 6.
3. **Accept the drift at ship time; rely on the release-amendment workflow to resync.** The 8.5.0 experience shows the amendment's "restore existing date" logic effectively re-syncs master to rel-branch's date (both converged on `2026-10-26` after the two amendment PRs merged). The amendment is already run for most ships (GHSAs typically publish post-ship), so this piggy-backs on existing cadence. Weakest invariant (requires an amendment run to be dispatched) but zero new code.

Option 1 is the cleanest fix. Option 3 is what we're already doing in practice; worth documenting as the explicit fallback until option 1 lands.

**Timing / impact on 8.5.0 ship:** none — observed post-ship. The two 8.5.0 amendment PRs (openemr/openemr#14880 for rel-850, openemr/openemr#14881 for master) resynced both branches to `2026-10-26` on merge. Final shipped state is identical across both branches.

**Cross-check:** confirmed via `gh api repos/openemr/openemr/contents/CHANGELOG.md?ref=<branch>` on both branches before the amendment merge — rel-850 heading was `2026-10-26`, master heading was `2026-10-27`. Post-amendment, both branches read `2026-10-26` and both carry the Security Fixes block.

**Systemic lesson:** `SystemClock`-driven derivations in release mutators have two legitimate consumption points (force-push time and merge time) that can disagree when crossing a UTC day boundary. For derivations where the two points MUST agree (like the "shipped date" on a CHANGELOG heading), the mutator should read from a tag-object-anchored source (committer date of the annotated tag), not from `SystemClock`. The tag object is created at a single well-defined moment and is immutable, so any later re-run of the mutator reads the same date regardless of when it runs. Related to G33's "first automated ship surfaced latent assumptions" family — the "both branches land identical CHANGELOG blocks" invariant held through 8.3.0/8.4.0/8.4.1 because those ships' Conductor-last-push and Finalize-run happened on the same UTC day; 8.5.0 was the first to straddle.

### G56 — Docker acceptance upgrade-cell FROM derivation moves from sql-latest to fsupgrade-based, with manifest-intersect fallback; removes `require_upgrade_cell` + master-row-carries-next skip criterion + `detect-upgrade-cell-skip.sh` entirely  *(SHIPPED 2026-11-13 via openemr/openemr#15261, plus openemr/openemr#15287 byte-identical sync of docker-acceptance-only.yml + openemr/openemr#15293 test-side version-contract fix)*

**STATUS: SHIPPED 2026-11-13.** Closes G53 at the source and supersedes G49 + G50's mechanisms (not the gap entries themselves — those stay as historical forensics). Removes four orchestration + script surfaces that existed only to work around the pre-G56 mechanism's shortcomings.

**Design change:** docker-side upgrade-cell FROM derivation moves from "max sql candidate in checkout's `sql/*-to-*_upgrade.sql`" to "`fsupgrade-<docker-version>.sh`'s `priorOpenemrVersion`, manifest-intersect-validated with X.Y.Z-only fallback."

New rule (`derive_from_version_fsupgrade` in `.github/scripts/lib/derive-from-version.sh`):

1. Read `docker-version` from the checkout → N
2. Read `docker/release/upgrade/fsupgrade-N.sh`'s `priorOpenemrVersion` → candidate
3. Fetch the shipped-versions manifest from `openemr/website-openemr/data/releases.json`
4. **Fast path:** if candidate ∈ manifest → return candidate
5. **Fallback:** filter manifest to X.Y.Z-shaped only (strips X.Y.Z.N patch entries to avoid `sql_upgrade.php`'s `strcmp`-based filter quirks); walk for highest shipped version strictly less than candidate → return that
6. **Fail loud** with override hint if nothing shipped below candidate

**Why fsupgrade-based for docker:** the entrypoint's `check_upgrade` in `docker/release/openemr.sh` gates on docker-version delta (fsupgrade-N chain) and `$v_database` delta (check_schema_upgrade fallback). The pre-G56 sql-derived FROM on master during active-dev-cycle resolved to the floating pre-release tag symmetric-scaffolded with master (same docker-version, same `$v_database` at cut), making both gate signals zero-delta and the upgrade cell a vacuous no-op — but the version-row assertion still required a bump, producing the G53 false-fail. The fsupgrade-based rule picks a FROM at docker-version=TO-1 on the fast path (fsupgrade-N.priorOpenemrVersion is shipped), or at docker-version<TO on the fallback path (named prior unshipped, walks to highest shipped X.Y.Z below). Either way `check_upgrade` has a real fsupgrade walk to perform. Works uniformly across active-dev-cycle AND between-cycles states — no per-state skip logic needed.

**Why X.Y.Z-only filter in the fallback:** `sql_upgrade.php`'s foreach uses `strcmp($file_from, $cli_from) < 0` to decide which upgrade files to skip. A patch-shaped `--from=8.0.0.3` lex-compares as > `"8.0.0"` / `"8.1.0"` / etc., causing sql_upgrade.php to skip upgrade files it should apply. Only X.Y.Z-shaped `--from` values interact correctly with the filter. The manifest can contain patch-overlay entries like `8.0.0.3` (shipped as standalone patches pre-automation), so the fallback must filter them out explicitly.

**Why package side stays unchanged:** `acceptance-package.yml` invokes `sql_upgrade.php` directly via `docker compose exec` (see `tests/Acceptance/bin/upgrade-package.sh:290-292`). No reliance on the docker entrypoint's `check_upgrade`/`check_schema_upgrade` gate, no coupling to docker-version or `$v_database` matching semantics. The existing sql-latest + manifest-intersect rule in `detect-acceptance-mode.sh::derive_from_version` is proven to work across all legacy rel branches today. The new fsupgrade-based rule would also produce the same FROM on rel-820 (both rules apply the X.Y.Z-shaped manifest filter and resolve to `8.0.0`) — so switching the package side would be functionally equivalent, not regressive, but offers no benefit either. Keeping the proven sql-latest rule on the package side and the new fsupgrade-based rule on the docker side means each derivation matches its side's actual coupling requirements without churning the package-side wiring.

**Walked-through behavior per branch under new rule:**

| Branch | docker-version | `fsupgrade-N.priorOpenemrVersion` | Shipped? | Resolved FROM | vs pre-G56 sql-rule |
|---|---|---|---|---|---|
| rel-850 | 16 | 8.4.1 | Yes | **8.4.1** | same (sql-latest = 8.4.1) |
| rel-840 | 15 | 8.4.0 | Yes | **8.4.0** | same (sql-latest = 8.4.0) |
| rel-830 | 13 | 8.2.0 | Yes | **8.2.0** | same (sql-latest = 8.2.0) |
| rel-820 | 12 | 8.1.1 | **No** (rel-810 abandoned) | fallback → **8.0.0** | sql-rule picked 8.1.1 (stale Docker Hub tag with docker-version=11); new rule picks shipped 8.0.0 at docker-version=9 |
| master (active-dev) | 16 | 8.4.1 | Yes | **8.4.1** | sql-rule picked 8.5.0 (= floating pre-release = G53 trigger); new rule picks shipped 8.4.1 |
| master (between-cycles) | 16 | 8.4.1 | Yes | **8.4.1** | same functional outcome as pre-G56 (previously skipped via criterion 2; now runs a real test against shipped 8.4.1) |

Note on rel-820: the longer fsupgrade chain (9 → 10 → 11 → 12) is correct — each `fsupgrade-N.sh` runs its own `sql_upgrade.php --from=<N-1's prior>`, each sql file's `#IfX` guards make reapplication idempotent, and each `$versionService->update()` at `sql_upgrade.php:569` writes the DB `version` row to version.php's current values. The fsupgrade files on rel-820 were seeded at their respective cut times and encode the correct prior at each boundary; the chain reaches rel-820's target DB state at docker-version=12.

**Post-merge follow-ups.** Two sibling PRs landed alongside G56 to close rough edges the primary refactor surfaced on rel branches:

- **openemr/openemr#15287 — byte-identical sync of `docker-acceptance-only.yml`.** G56 removed the `require_upgrade_cell` input from `acceptance-docker.yml`'s `workflow_call` surface. `acceptance-docker.yml` IS in the byte-identical manifest, but `docker-acceptance-only.yml` (a workflow_call consumer of it) was intentionally NOT synced pre-G56 because its runtime `--ref master` guard means no rel-branch copy ever actually runs. That rationale held for runtime but missed lint-time: `actionlint-docker` lints every workflow YAML in the tree regardless of where it fires, and after the G56 sync landed on rel-850, the rel-850 copy of `docker-acceptance-only.yml` still passed `require_upgrade_cell: true` to the now-updated reusable — actionlint caught the stale contract and failed the sync PR's pre-commit. Fix: add `docker-acceptance-only.yml` to the byte-identical manifest. Runtime invariant stays master-only via its own `--ref` guard; the sync just keeps the workflow_call contract lint-valid on every branch. Only rel-850 was affected at merge time because rel-830 and rel-840 predate #14215 (which added `require_upgrade_cell`) — their `docker-acceptance-only.yml` copies never passed that input, so they had nothing stale to flag.

- **openemr/openemr#15293 — test-side version-contract gating for pre-8.1.0 FROM versions.** rel-820's fsupgrade-12.prior=`8.1.1` isn't shipped (rel-810 abandoned), so G56's manifest-intersect fallback walks to the next shipped X.Y.Z below: `8.0.0`. The fresh-install-from cell boots `openemr/openemr:8.0.0` and runs the current `VersionApiAcceptanceTest`, which asserts `v_major`/`v_minor`/`v_patch` are ints via `assertIsInt`. But `VersionService`'s cast-to-int was added in openemr/openemr#11428, first shipping in 8.1.0 — 8.0.0's `/api/version` returns the DB driver's numeric strings. Test failed on the rel-820 sync PR despite the upgrade cell itself passing. Fix: add a `FIRST_INT_VERSION = '8.1.0'` constant to the test, gate the `assertIsInt` branch on `version_compare($expected, FIRST_INT_VERSION, '>=')`, and accept int-or-digits-only-string below that. The test contract is now version-range-aware; pre-8.1.0 FROM versions are held only to the weaker "digits" contract they predated. **Pattern worth remembering:** when the manifest-intersect fallback can legitimately walk to old shipped versions, acceptance assertions must be contract-aware per version range — the FROM is a real historical release, so testing it against today's harness requires knowing which contracts that release carried. Not a test deficiency; a general shape for test-harness designs that exercise historical release artifacts.

**Timing / impact:** both follow-ups landed within 48 hours of G56's merge. Neither alters G56's design — they're the two "the new rule works, but these two seams exposed stale state elsewhere" findings that needed resolution for CI parity across all rel branches.

**What this PR removes:**

- `.github/scripts/detect-upgrade-cell-skip.sh` — deleted. Its criterion 1 (from_tag OCI revision == master) never fires under the new rule (FROM always derives to a shipped version, never to master's build). Criterion 2 (master row carries `next`) is unnecessary — the new rule produces a working test in between-cycles state (master always has a real delta against the shipped `fsupgrade.priorOpenemrVersion`).
- `.github/scripts/lib/release-targets-queries.sh` + `master_row_carries_next` predicate — only consumers were criterion 2 and the orchestrator's `require_upgrade_cell` enrichment; both go away.
- `require_upgrade_cell` input on `acceptance-docker.yml` + `docker-build-release.yml` + pass-through from orchestrator — existed only to loud-fail when criterion 2 silent-skipped during release-mode; no criterion 2 means no need for the guardrail.
- `docker-release-orchestrator.yml`'s `master_row_carries_next` call in compute-matrix + `require_upgrade_cell` enrichment + dispatch arg handling — dead code.
- BATS suites: `tests/bats/ci-scripts/detect-upgrade-cell-skip/` + `tests/bats/ci-scripts/release-targets-queries/` — tests for the deleted scripts.
- Byte-identical manifest entries for the two deleted scripts.

**What this PR adds:**

- `derive_from_version_fsupgrade` function in the existing `.github/scripts/lib/derive-from-version.sh` shared lib.
- `tests/bats/ci-scripts/derive-from-version/fsupgrade.bats` with positive cases (rel-850/rel-840/master shapes) + manifest-intersect fallback cases (rel-820 with abandoned rel-810 scaffolding) + X.Y.Z-only filter cases + distinct negative error paths.

**Wired changes to existing files:**

- `.github/workflows/acceptance-docker.yml::resolve-from-tag` — now fetches the manifest inline (curl + jq, same URL as `detect-acceptance-mode.sh`'s `SHIPPED_VERSIONS_MANIFEST_URL`) and calls `derive_from_version_fsupgrade` instead of the inline sql-based logic.

**Historical context:** this is the fourth iteration of docker-side FROM derivation.

| Iteration | Mechanism | Failure mode | Closed by |
|---|---|---|---|
| Original | Hardcoded `latest` default on from_tag | On rel branches not holding `latest`, FROM → downgrade (`8.4.1 → 8.2.0`) with no DB-downgrade machinery | G50 (2026-10-06) |
| G50 | sql-latest (no manifest intersect on docker side) | On master during active-dev-cycle, FROM → floating pre-release that's byte-identical-scaffolded with master → no real delta → vacuous no-op → false version-row-assertion fail | G56 (this PR) |
| G49 | Added `require_upgrade_cell` guardrail + between-cycles skip | Worked around G50's shortcomings but introduced the `master_row_carries_next` dependency on release-targets.yml state | superseded by G56 (no skip logic needed) |
| G56 | fsupgrade-N.priorOpenemrVersion + manifest-intersect fallback | — | — |

**Systemic lesson:** the pre-G56 docker-side derivation tried to use the SAME signal the package side uses (max sql-candidate) because the sql-upgrade file naming is a convenient shared source of truth. But docker and package have fundamentally different coupling to their FROM selection: package runs `sql_upgrade.php` directly (works for any X.Y.Z → next with a sql chain), docker gates on docker-version + `$v_database` delta inside the entrypoint (needs FROM at a specific docker-version boundary). Selecting FROM from the signal that matches THE actual coupling (fsupgrade-N scaffolding on the docker side; sql-latest on the package side) eliminates the cross-side design debt. The pattern generalizes: when a test's FROM must match a specific scaffolded invariant, derive FROM from the scaffolding metadata itself, not from an adjacent proxy.

### G57 — DCR status change (#15449) missed an acceptance assertion; master's nightly docker build failed for 11 days and froze `:dev`/`:next`/`:8.6.0`, and the orchestrator stayed green the whole time  *(behavior SHIPPED 2026-12-06 via openemr/openemr#15887 + openemr/openemr#15892; detection gap closed by the `docker-tag-freshness.yml` monitor, openemr/openemr#15932)*

**STATUS:** the frozen tags and the assertion are fixed. For the detection gap (openemr/openemr#15932), `.github/workflows/docker-tag-freshness.yml` now checks every `release-targets.yml` tag on Docker Hub daily at 12:00 UTC. When a tag hasn't been pushed in 50h (about two missed nightlies), it fails and opens, or comments on, a tracking issue, then closes the issue once every tag is fresh again. It checks the outcome (tags moving), not the orchestrator, so it also catches an orchestrator that never fires. Waiting on child runs inside the orchestrator and a `workflow_run` failure listener were the other options in #15932; neither was needed once the outcome is checked.

**What happened:** openemr/openemr#15449 (merged 2026-11-25) changed dynamic client registration (DCR) to return 201 Created per RFC 7591 §3.2.1. It missed the inline `assertSame(200, …)` in `tests/Acceptance/OAuth/OAuth2ApiEnabledTest.php`. Starting with the 2026-11-26 nightly, every master `docker-build-release.yml` run (`8.6.0,dev,next`) failed its acceptance gate with `Failed asserting that 201 is identical to 200` on every to-tag and upgrade cell. The gate blocked publish, as designed, so `openemr/openemr:dev`, `:next` and `:8.6.0` stayed on the 2026-11-24 digest until 2026-12-06. (The 2026-11-25 nightly also failed, but on an unrelated `AppointmentPersistenceAcceptanceTest` flake. #15449 merged an hour after that run.)

**Why nothing caught it:**

1. **PR-time acceptance never boots the PR's code for this kind of change.** On PRs, `acceptance-docker.yml` boots the published `next` image. The one exception is a PR that changes `docker/release/**`: its to-tag and upgrade-target cells boot a locally built `pr-built` image instead, but that image is the PR's Dockerfile cloning master's product code from GitHub, so it still doesn't test the PR's PHP changes. Likewise, `acceptance-package.yml` tests the released tarball unless `tools/release/`, `build.xml` or `.gitattributes` changed. #15449's CI was green because neither run exercised the new 201 behavior.
2. **The orchestrator hides child failures.** `docker-release-orchestrator.yml` dispatches each row with `gh workflow run docker-build-release.yml` and exits. Its run is green as soon as the dispatches are accepted, so 11 consecutive red master builds showed up as 11 green orchestrator runs. The health monitors in `RELEASE_PROCESS.md` (release-mechanism smoketest, recovery-path smoketest, byte-identical validation) don't look at `docker-build-release.yml` outcomes.
3. **The stale `next` image then masked the fix.** PR docker acceptance boots `next`, which still returned 200. So a PR that pinned the assertion to 201 would have failed its own docker cells until `next` was republished. That forced a two-step fix.

It was found by hand on 2026-12-06 while preparing the rel-860 cut. The same assertion also failed openemr/openemr#15884's build-tarball acceptance (it touched `tools/release/`), and it would have blocked release-prep's tarball gate on rel-860.

**Fix:**

1. openemr/openemr#15887 (2026-12-06 10:27 UTC) added `tests/Acceptance/Support/OAuth2/DcrStatus.php`, a version gate keyed on `AcceptanceContext::expectedVersion()` using the same pattern as `UiSeedingTrait::patchLegacyDialogIdOnPreFixRelease()`. It expects 200 before 8.6.0 and accepts 200 or 201 from 8.6.0 on, and both `OAuth2ApiEnabledTest` and `AuthCodeFlow` use it. A manual orchestrator dispatch then republished `:dev`/`:next`/`:8.6.0` at 10:48 UTC.
2. openemr/openemr#15892 (2026-12-06 21:49 UTC), once `next` returned 201, narrowed 8.6.0+ to exactly 201.
3. openemr/openemr#15449 was retitled `fix(oauth2)!:` so `ChangelogGenerator` files it under Breaking Changes. The generator reads the PR title, not the commit message, so a CHANGELOG hand-edit would have been overwritten by the next regeneration or release amendment.

**Timing / impact on 8.6.0 ship:** none after the fix. rel-860 was cut 2026-12-07 from a master that already carried both fixes.

**Systemic lessons:**

- **An intentional behavior change needs a version-gated acceptance assertion, landed in two steps.** First accept both values on the new version, then pin it once `next` is republished. Documented in `artifact-acceptance-testing-plan.md` under "Product bugs frozen into from_tag images".
- **A fan-out that doesn't wait is not a signal.** A green orchestrator run means "dispatched", not "published". The `docker-tag-freshness.yml` monitor (#15932) now checks each tag's push time on Docker Hub daily; for an immediate check, operators still look at the child `docker-build-release.yml` run. This is the same detection class as G49, where tags froze for 13 days and were also found by noticing tags not moving.

### G58 — rel-820 build-tarball upgrade cells 404 on a nonexistent `v8_0_0` GitHub Release  *(fixed by a rel-820-only upgrade skip, openemr/openemr#15930)*

**STATUS: FIXED (openemr/openemr#15930).** Before the fix it was worked around twice by admin-merging the affected byte-identical sync PR.

**Symptom:** whenever a byte-identical sync PR carries `tools/release/` changes to rel-820, package acceptance switches to build-tarball mode and all four upgrade cells (`upgrade`, `wizard-upgrade` × tar/zip) fail at "Boot tarball artifact (from_version)":

```
==> Downloading https://github.com/openemr/openemr/releases/download/v8_0_0/openemr-8.0.0.tar.gz
curl: (22) The requested URL returned error: 404
```

Seen on 2026-10-19 (run 39312818888, admin-merged as openemr/openemr#14713) and 2026-12-06 (openemr/openemr#15908, carrying openemr/openemr#15884's changelog changes, admin-merged 2026-12-07). Released-tarball runs on rel-820 (the usual sync PRs) don't run the upgrade cells, so they pass.

**Root cause:** `derive_from_version` in `.github/scripts/detect-acceptance-mode.sh` intersects the "from" versions of rel-820's `sql/*-to-*_upgrade.sql` files (`7.0.0` … `8.1.1`) with the FINAL entries in `website-openemr/data/releases.json` and takes the highest. 8.1.0 and 8.1.1 never shipped, so the highest shipped match is `8.0.0`. The script assumes "FINAL in the manifest" means "tarball on GitHub Releases", but 8.0.0 predates automated releases and has no `v8_0_0` GitHub Release (only `v8_0_0_2` and `v8_0_0_3` exist).

**Fix:** `detect-acceptance-mode.sh` now emits `run_upgrade`, and `acceptance-package.yml` drops the upgrade and wizard-upgrade cells when it is `false`. It is `false` only for the exact known case: a checkout whose `version.php` is on the 8.2.x line with an auto-derived `from_version` of `8.0.0`. The step logs a `::notice::` and writes the reason to the step summary.

The skip is deliberately not "skip when the from-tarball is missing". On every other line a missing from-tarball is a real problem, so the upgrade cells still run and fail loudly. An explicit `from_version` dispatch input is never skipped either. BATS regression cases pin `run_upgrade=true` for the real master, rel-860, rel-850, rel-840 and rel-830 shapes, for an 8.2.x patch cycle that derives `8.2.0`, and for a derived `8.0.0` on any other line. rel-800 does not carry `acceptance-package.yml`, so it is not affected. A general fallback (pick the newest from-version that has a GitHub Release) was rejected because it would turn a missing tarball into a quiet change of what gets tested.

Removing rel-820 from `release-targets.yml` would make the guard dead code; delete it then.

**Timing / impact on 8.6.0 ship:** none after the fix. rel-860 was cut 2026-12-07 from a master that already carried both fixes.

**Systemic lessons:**

- **An intentional behavior change needs a version-gated acceptance assertion, landed in two steps.** First accept both values on the new version, then pin it once `next` is republished. Documented in `artifact-acceptance-testing-plan.md` under "Product bugs frozen into from_tag images".
- **A fan-out that doesn't wait is not a signal.** A green orchestrator run means "dispatched", not "published". The `docker-tag-freshness.yml` monitor (#15932) now checks each tag's push time on Docker Hub daily; for an immediate check, operators still look at the child `docker-build-release.yml` run. This is the same detection class as G49, where tags froze for 13 days and were also found by noticing tags not moving.

### G58 — rel-820 build-tarball upgrade cells 404 on a nonexistent `v8_0_0` GitHub Release  *(fixed by a rel-820-only upgrade skip, openemr/openemr#15930)*

**STATUS: FIXED (openemr/openemr#15930).** Before the fix it was worked around twice by admin-merging the affected byte-identical sync PR.

**Symptom:** whenever a byte-identical sync PR carries `tools/release/` changes to rel-820, package acceptance switches to build-tarball mode and all four upgrade cells (`upgrade`, `wizard-upgrade` × tar/zip) fail at "Boot tarball artifact (from_version)":

```
==> Downloading https://github.com/openemr/openemr/releases/download/v8_0_0/openemr-8.0.0.tar.gz
curl: (22) The requested URL returned error: 404
```

Seen on 2026-10-19 (run 39312818888, admin-merged as openemr/openemr#14713) and 2026-12-06 (openemr/openemr#15908, carrying openemr/openemr#15884's changelog changes, admin-merged 2026-12-07). Released-tarball runs on rel-820 (the usual sync PRs) don't run the upgrade cells, so they pass.

**Root cause:** `derive_from_version` in `.github/scripts/detect-acceptance-mode.sh` intersects the "from" versions of rel-820's `sql/*-to-*_upgrade.sql` files (`7.0.0` … `8.1.1`) with the FINAL entries in `website-openemr/data/releases.json` and takes the highest. 8.1.0 and 8.1.1 never shipped, so the highest shipped match is `8.0.0`. The script assumes "FINAL in the manifest" means "tarball on GitHub Releases", but 8.0.0 predates automated releases and has no `v8_0_0` GitHub Release (only `v8_0_0_2` and `v8_0_0_3` exist).

**Fix options:** see openemr/openemr#15930. The recommended fix is to pick an upgrade-from version only when its GitHub Release tarball exists, and to skip the upgrade cells with a visible step-summary notice when none qualifies. It needs guardrails, because the same script drives release-prep's pre-publish tarball gate:
- skip only on a definite 404 and fail loudly on any other error;
- leave 8.2.0+ rows unchanged, covered by BATS negative-wall cases;
- confirm `All Checks Passed` treats skipped cells as passing.

Dropping rel-820 from `release-targets.yml` would make the fix moot.

**Timing / impact on 8.6.0 ship:** none. It only affects rel-820 PRs that touch `tools/release/`.

**Systemic lesson:** a shipped-versions manifest and a download location are different contracts. "FINAL in `releases.json`" covers releases published long before GitHub Releases carried the tarballs. Any consumer that turns a manifest entry into a download URL must check the URL exists, or know which era the entry comes from.

## Followup opportunities (not yet gap-numbered)

Items surfaced during planning discussions or from operator experience that don't yet warrant a full gap entry — typically because they're extrapolations from existing patterns rather than confirmed bugs, or because they're operator-side observations that haven't been formalized. Move to a real G-entry when concrete scope + investigation are lined up. Kept here so option-listing across future planning sessions doesn't depend on session context.

- **Version-display test coverage expansion.** Version-derivation regressions currently have three signals split across three surfaces (per openemr/openemr#13635 + openemr/openemr#13790): the About-page/file signal in `VersionDisplayAcceptanceTest.php` (Panther, in-process), the DB `version` table signal in `tests/Acceptance/bin/boot-package.sh` + `tests/Acceptance/bin/upgrade-package.sh` (shell-level query), and the `/api/version` signal in `VersionApiAcceptanceTest.php` (Panther, HTTP). Additional version-leakage points (admin banner, healthcheck endpoints, other API surfaces that echo version) could each be added to whichever of these three surfaces is the natural owner, catching different classes of version-derivation regression. Extrapolation from G35's demonstration that a single version-derivation bug can silently break every acceptance-gate cell; not currently gap-numbered because no concrete extra signal has been picked. Related to the acceptance-surface refactor plan in `artifact-acceptance-testing-plan.md`.

- **`docker-build-release-on-tag.yml` sibling for the docker path.** The tarball path has `build-release.yml` (workflow_dispatch, for manual re-runs of the build) + `build-release-on-tag.yml` (consumes the `openemr-tag` `repository_dispatch` event emitted by the conductor merge — auto-fires when the release tag is created). The docker path has only `docker-build-release.yml` (workflow_dispatch). Mirroring the on-tag pattern for docker — a sibling that also consumes `openemr-tag` — would remove one manual-dispatch dependency from the ship flow and parallel the tarball trigger contract. Not currently gap-numbered because it's a design suggestion, not a bug — but worth remembering as a possibility if we're refactoring the docker publish chain for other reasons (e.g. G34's medium-term package-tarball-based release image build). Any implementation would need to preserve the current docker orchestration entry point (`docker-release-orchestrator.yml` firing off the finalize merge's push to `release-targets.yml`), not replace it.

- **Bb E2E flake investigation** (`Bb` = the flakiest test on core E2E per operator experience). Pre-AI-assist debug points at password-strength JS on the staff-create form; hypothesis unproven. Not currently gap-numbered because no confirmed root cause + no attempt to reproduce systematically. Worth remembering when doing acceptance-test work (the same flake may surface in ported acceptance tests) or when doing E2E infrastructure changes that touch the staff-create flow.

## Timing picture: who does what, when

Consolidates "what the conductor handles automatically" vs "what's
manual" vs "when it happens in the release cycle."

| Work | Who | When |
|---|---|---|
| `version.php` strip `-dev` → `X.Y.Z` | Conductor (rel-scope) | **Release time** (in release-prep PR) |
| OpenAPI version bump | Conductor (rel-scope) | Release time |
| `swagger/openemr-api.yaml` regen | Conductor (rel-scope) | Release time |
| `docker/production/docker-compose.yml` image pin | Conductor (rel-scope) | Release time |
| **Docker upgrade machinery on rel branch** (3 docker-version flags + new `fsupgrade-N.sh` + Dockerfile two-block manifest) | **Manual** | **Release time** (must be in the image baked at tag creation; in or alongside the release-prep PR before it merges) |
| **Docker upgrade machinery on master** (same files, byte-equal copy of the new `fsupgrade-N.sh`) | **Manual cross-branch sync** | **Release time** (master's image needs the same fsupgrade chain entry for forward-upgrade compatibility from rel-branch image → master image) |
| **Next-cycle SQL skeleton on rel branch** (`sql/<just-released>-to-<next>_upgrade.sql`, blank with long header) | **Manual** (G3: `SqlUpgradeSkeletonMutator` is master-only + unwired today) | **Cut time** (start of next cycle, i.e., after this release ships, to prep for the next one) |
| **Next-cycle SQL skeleton on master + file-rename dance** | **Manual for intermediate-minor case** (`MasterSqlPatchBridgeMutator` shipped via G12 / `patch-prep-automation.yml` handles the same-minor patch bridge; the rename dance for intermediate-minor releases is still manual) | **Cut time** |
| **`version.php` advance to next-dev on rel branch** (e.g., `8.1.1` → `8.1.2-dev`) | **Manual `$v_patch` bump** — that manual bump then fires `patch-prep-automation.yml` (G2 / G12; workstream 6), which runs `PatchPrepReleaseTargetsMutator` and opens the paired prep PRs. The bump itself remains a maintainer action. | **Cut time** (post-release, set the intent state for the next cycle) |
| **`version.php` advance on master + bridge SQL + OpenAPI bump + release-targets master-row bump** (when cutting a NEW rel branch from master) | **`branch-cut-automation.yml`** (G5 / workstream 2, shipped 2026-07-01 as openemr/openemr#12696 — 4 mutators including `VersionPhpMasterMutator` fire on `create` for `rel-[0-9]*0`; first end-to-end exercise was rel-820 on 2026-07-02) | **At new rel-branch cut time** (master-side, distinct from rel-branch per-release cut) |

## Docker Hub tag model + `openemr_version_ref` pattern

**Relocated to `RELEASE_PROCESS.md`.** The `dev`/`next`/`latest`
slot semantics, the ship-time slot-promotion shuffle across
`.github/release-targets.yml` rows, and the `openemr_version_ref`
branch-tip vs tag-pin cycle a rel-branch row moves through across
a release are all documented in the `Docker Hub tag model` section
of `openemr/openemr`'s `docs/RELEASE_PROCESS.md`. See that runbook
for the reference material; the treatment here was written before
the runbook existed.

## Terminology: two distinct "cut time" contexts

The word "cut" gets used two different ways in the release cycle:

- **Per-release cut time on the rel branch** — start of the next
  release cycle on an existing rel branch (e.g., starting 8.1.2 work
  after 8.1.1 ships). SQL skeleton + version.php-to-next-dev work
  happens here.
- **New rel branch cut time on master** — actually cutting a new rel
  branch (e.g., cutting rel-820 from master). Master-side big bump
  (`version.php`, OpenAPI, release-targets master row, bridge SQL,
  etc. — see master-side branch-cut checklist above) happens here.

## Historical: pre-automation release sequence (reference)

**Historical — retained for reference only.** This is the full PR
sequence that would have been walked by hand to release 8.1.1 from
rel-810 before the release-mechanism migration completed. 8.1.1 was
abandoned; 8.2.0 was the first release cut end-to-end via the
migrated pipeline (see the Quick context above), and subsequent
releases use `RELEASE_PROCESS.md` as the canonical runbook.

Kept here because the step-by-step captures the mechanical work that
several automation slices (workstreams 2, 3, 6) collapsed away — a
useful cross-reference when reasoning about what a given mutator or
workflow now handles. Do NOT use as a runbook for real releases.
Numbered by ordering constraint.

### Pre-release (before pushing version.php bump on rel-810)

**P1. Docker upgrade machinery on rel-810** (PR against rel-810).
Increment all 3 docker-version files to 11 (`/docker-version`,
`/sites/default/docker-version`,
`/docker/release/upgrade/docker-version`). Add new
`docker/release/upgrade/fsupgrade-11.sh` (copy fsupgrade-10.sh +
~5 substitutions: `priorOpenemrVersion="8.1.0"`, header comment
"Upgrade number 11", "from prior version 8.1.0", two echo statements).
Add `upgrade/fsupgrade-11.sh \` to docker/release/Dockerfile lines
280-291 COPY block AND `/root/fsupgrade-11.sh` to lines 294-304
chmod block.

**P2. Docker upgrade machinery on master** (PR against master).
Same set of changes as P1 — `fsupgrade-11.sh` is byte-equal to
rel-810's copy; 3 docker-version files bump to 11; Dockerfile two
blocks updated. Cross-branch sync requirement (each branch's image
carries its own copy of the fsupgrade chain).

### Release trigger

**P3. Version bump on rel-810** (PR against rel-810). Bump
version.php from `8.1.0` (no `-dev`) → `8.1.1-dev` ($v_patch '0' →
'1', add `-dev` to $v_tag). This represents "rel-810 is now actively
preparing 8.1.1." When P3 merges, the push to rel-810 triggers
`release-prep.yml`:

- Conductor's `branch-to-version.php` resolves target = 8.1.1
  (looks at existing tags, sees v8_1_0, returns next patch)
- Conductor mutators (rel-scope) apply: VersionPhpMutator strips
  `-dev` → 8.1.1; OpenApiVersionMutator bumps to 8.1.1;
  SwaggerRegenMutator regenerates; DockerComposeProductionMutator
  pins; (SqlUpgradeSkeletonMutator is master-only — doesn't fire)
- peter-evans opens DRAFT `release-prep/rel-810` PR with the
  conductor mutations
- Dispatches `openemr-rel-cut` event (first run, or
  `openemr-rel-update` if not first)

**P4. release-targets master row → pre-release stage 2** (PR against
master). Bump rel-810 row: `docker_tags: 8.1.0,next → 8.1.1,next`
AND `openemr_version_ref: v8_1_0 → rel-810` together (validator
requires alignment). Daily orchestrator builds now publish rel-810
HEAD content to `openemr/openemr:8.1.1` and `openemr/openemr:next`.
Can land any time after rel-810's version.php is at 8.1.1-dev so
the validator's docker_tag↔version.php check passes (it reads
rel-810 HEAD's version.php for `openemr_version_ref: rel-810`).

### Ship

**P5. Merge the release-prep PR** (the one peter-evans opened in
P3). Two paths:

- **Recommended path: via `ship-release.yml`.** From any host with
  gh: `gh workflow run ship-release.yml --repo openemr/openemr-devops -f version=8.1.1 -f rel_branch=rel-810`.
  The orchestrator's preflight evaluates every unmerged target's
  readiness, then merges in strict order (today: Infra → Conductor
  → Docs; post-workstream-1: Conductor → Docs).
- **Direct path:** simply merging the conductor PR
  (`openemr:release-prep/rel-810`) in the GitHub UI fires the
  conductor's `finalize` job, which mints the tag and dispatches
  `openemr-tag` independently of ship-release.yml. Loses the
  multi-PR-merge-ordering safety net but works if ship-release.yml
  is itself blocked.

⚠️ **Pre-ship blocker discovered 2026-06-24:** the current Infra PR
slot (openemr-devops PR #760, `release-rotation/auto`) is frozen
with pre-docker-migration content from 2026-06-10. Its diff edits
paths now deleted on devops master:
`docker/openemr/8.0.0/Dockerfile`, `docker/openemr/current`,
`dependabot.yml` references to `docker/openemr/*` (all 404 on master
today). `release-rotation.yml` runs successfully on every dispatch
but skips force-push + PR-update because the diff against the
already-rotated branch is empty — PR #760 stays frozen indefinitely.
Shipping via `ship-release.yml` today would either (a) block on PR
#760's unmergeable state or (b) silently undo the docker migration
on merge. **Workstream 1 (migration doc, ~1 day) collapses
ship-release to a 2-PR shape that eliminates the Infra slot
entirely**, unblocking this ship path. After workstream 1, PR #760
becomes a dangling OPEN PR — close manually as cosmetic cleanup.
The "Direct path" above sidesteps the blocker but doesn't help if
the docs PR needs to merge first per the merge-order rules.

On merge: finalize job creates the annotated `v8_1_1` tag from
the merge commit, dispatches `openemr-tag` to openemr-devops +
website-openemr + demo_farm_openemr. `build-release-on-tag.yml`
(in openemr-devops) consumes the dispatch, runs build-release.yml:
preflight → version-bump safety net → changelog → compatibility →
package assemble (tarball + zip) → checksum → push tag (defensively
— conductor already did) → `gh release create --verify-tag` →
`gh release upload` (tarball + zip + checksums + changelog) →
changelog-pr (PRs to rel-810 + master with the rendered CHANGELOG).
`release-announcements.yml` (in openemr-devops) renders forum /
chat / X / Facebook / LinkedIn / mail drafts into a workflow
artifact.

### Post-release

**P6. release-targets master row → stage 3 + slot shuffle** (PR
against master, single coordinated edit across multiple rows).
Two distinct changes in one PR:

a. *rel-810 row ref pin*: `openemr_version_ref: rel-810 → v8_1_1`.
   Daily images now lock to v8_1_1's immutable content instead of
   moving with rel-810 HEAD.

b. *Slot shuffle* (`next` → `latest` promotion — see the "Docker
   Hub tag model + `openemr_version_ref` pattern" pointer above,
   which redirects to `RELEASE_PROCESS.md`'s full treatment):

   | row | docker_tags before | docker_tags after |
   |---|---|---|
   | master | `8.2.0,dev` | `8.2.0,dev,next` |
   | rel-810 | `8.1.1,next` | `8.1.1,latest` |
   | rel-800 | `8.0.0,8.0.0.3,latest` | `8.0.0,8.0.0.3` |
   | rel-704 | `7.0.4` | `7.0.4` (no change) |

   `next` moves from rel-810 to master (because no rel-820 has been
   cut to take it). `latest` moves from rel-800 to rel-810 (rel-810
   is now the current GA). rel-800 keeps its version-numbered tags
   but drops `latest`.

**P7. Advance rel-810 to next-dev** (PR against rel-810). Bump
version.php from `8.1.1` → `8.1.2-dev` (G2 — no auto-bump
mechanism). Sets intent state for the next 8.1.x cycle.

**P8. Cut-time SQL skeleton for next cycle** (PR(s) — could be
combined with P7 on rel-810 side). Add blank
`sql/8_1_1-to-8_1_2_upgrade.sql` on rel-810 (long Comment Meta
Language Constructs header copied from prior file; body empty).
Add the same blank on master (cross-branch sync). On master, if a
next-minor bridge file exists (it doesn't currently — master is at
8.2.0-dev with `sql/8_1_1-to-8_2_0_upgrade.sql`), the file-rename
dance applies: `sql/8_1_1-to-8_2_0_upgrade.sql` →
`sql/8_1_2-to-8_2_0_upgrade.sql`. **Currently doesn't apply for the
8.1.1 → 8.1.2 transition** because master's existing bridge is
`8_1_1-to-8_2_0` and the new blank `8_1_1-to-8_1_2` would slot in
front of it — but that requires renaming `8_1_1-to-8_2_0` →
`8_1_2-to-8_2_0`. So actually it DOES apply here.
**TODO: verify the rename direction with maintainer when this step runs.**

**Note (2026-06-30):** P8's framing above is scoped to the canonical
8.1.1 release sequence (the SQL skeleton work happens here as part of
the same post-ship cleanup chain). The broader patch-cycle bootstrap
case — including this same SQL skeleton work on **both** rel + master
plus docker upgrade scaffolding plus the master release-targets row
insert — is now handled separately by **G12 / workstream 6
(patch-prep automation, PR #12697)**. Once workstream 6 ships, P8 is
absorbed into the patch-prep workflow's master-side PR for every
patch transition (8.1.1 → 8.1.2-dev triggers it, etc.). P8 stays in
the canonical sequence here for the manual baseline; consult G12 for
the automated end-state.

### Implied (ride-along on other PRs)

- The `release-prep/rel-810` PR opened in P3 contains the conductor's
  mutations: version.php strip-dev, OpenAPI bump to 8.1.1, swagger
  regen, docker/production/docker-compose.yml pin to 8.1.1.
- CHANGELOG.md PRs (auto-opened in P5 by build-release-on-tag) land
  on both rel-810 and master after merge — maintainer reviews +
  merges these separately.
- website-openemr opens its own `release-docs/<version>` PR on the
  rel-cut/rel-update dispatch (in P3); ship-release.yml (manual)
  coordinates merging the 3-PR contract once the rel-810 prep PR is
  ready to merge.

### Ordering constraints summary

- P1, P2 can be parallel (different branches).
- P4 must follow P3 (so rel-810's version.php is at 8.1.1-dev for
  validator alignment).
- P5 must follow both P3 and P4 (release-prep PR can't merge until
  the docker-upgrade-machinery + version.php bump are all in place).
- **P5 also blocked on workstream 1 of the release-mechanism migration
  doc** (delete rotation slice + collapse ship-release to 2-PR shape)
  — see the ⚠️ pre-ship blocker note above. Workstream 1 must land
  before P5's `ship-release.yml` path will work cleanly.
- P6, P7, P8 all post-P5.
- P8's rename dance on master only matters if a next-minor bridge
  file is present on master at that time (currently is).

## Manual procedure: master-side actions when cutting a new rel branch

**Status:** most of this work is now automated by
`branch-cut-automation.yml` + the 4 branch-cut mutators (G5 /
workstream 2, shipped 2026-07-01 as openemr/openemr#12696; first
end-to-end exercise was rel-820, 2026-07-02). This checklist is kept
as (a) the mental model for what the automation does — useful when
diagnosing a failed cut or drafting workflow changes — and (b) the
manual fallback if the automated workflow needs to be bypassed. Each
step below annotates its automation status inline where relevant.

**Trigger event:** cutting a new `rel-NNN0` branch from master
(e.g., `git push origin master:rel-820`). The new rel branch inherits
master's tree verbatim; master's own version state then needs to
advance to represent "the next planned cut."

**Steps on master, in order** (open one PR with all of them):

1. **`version.php`** — bump `$v_minor` by 1, reset `$v_patch` to `'0'`,
   keep `$v_tag = '-dev'`. Example: `8.1.1-dev` → `8.2.0-dev`.
   - `$v_major` only bumps for major-version transitions (rare; e.g.,
     7.0.4 → 8.0.0); not in scope here.
   - `$v_realpatch` stays at `'0'` (only used by the patch-flow path).

2. **`src/RestControllers/OpenApi/OpenApiDefinitions.php`** — update
   the `version: 'X.Y.Z'` value in the `#[OA\Info(...)]` attribute
   (line 17 as of 2026-06-22) to match. Format probably matches
   `<MAJOR>.<MINOR>.<PATCH>` without the `-dev` suffix (Swagger/OpenAPI
   conventions don't typically carry `-dev`). Example: bump to `'8.2.0'`.

3. **Regenerate `swagger/openemr-api.yaml`** from
   `OpenApiDefinitions.php`. The conductor's `SwaggerRegenMutator`
   normally does this, but on master-side manual cut it has to be
   triggered by hand. (TODO: find the build command — likely a `composer`
   script or `php bin/...` invocation. Inspect `composer.json` scripts
   or look at how `SwaggerRegenMutator` does it internally.)

4. **Bridge SQL upgrade script** at `/sql/` — create a blank skeleton
   for the transition between the last released minor and the new dev
   minor. Naming convention (per existing files like
   `sql/8_0_0-to-8_1_0_upgrade.sql`): `<from>_to_<to>_upgrade.sql`.
   Example: when bumping master to 8.2.0-dev after rel-810 has shipped
   8.1.x, the new file is `sql/8_1_1-to-8_2_0_upgrade.sql` (or
   whichever 8.1.x was the last released).
   - **Header content:** copy the long Comment Meta Language Constructs
     header (`#IfNotTable`, `#IfTable`, `#IfColumn`, etc.) verbatim
     from the most recent prior upgrade file (e.g.,
     `sql/8_1_0-to-8_1_1_upgrade.sql`). The header is the same across
     every upgrade file — copy-paste-friendly.
   - The blank file is just header + (no SQL statements yet); SQL
     content gets added as features land on master targeting that
     next minor.
   - **See the per-release-on-rel-branch section below** for what
     happens to this file when subsequent rel-branch releases later
     insert intermediate minors (the "weird" cross-branch dance that
     can require renaming this master file).

5. **`.github/release-targets.yml` master row** — bump `docker_tags`
   to the new dev minor. Current row (as of 2026-06-22):
   ```yaml
   - branch: master
     docker_tags: 8.1.1,dev
     openemr_version_ref: master
   ```
   Becomes (after master moves to 8.2.0-dev):
   ```yaml
   - branch: master
     docker_tags: 8.2.0,dev
     openemr_version_ref: master
   ```
   `openemr_version_ref: master` stays — it always tracks master HEAD.
   `docker_tags`'s first value mirrors `$v_major.$v_minor.$v_patch`
   from `version.php`; `dev` floating tag stays.
   - The `docker-validate-release-targets.yml` PR check enforces this
     alignment, so a mismatch fails the PR — good safety net.

6. **Add the new rel branch's row** to `.github/release-targets.yml`
   (separate from the master bump but typically in the same PR).
   See planning doc's "Branch-cut process under the final model" for
   the rel-side configuration.

7. **Docker upgrade machinery** (3 files + a new script + Dockerfile
   edit) — only required if the new minor introduces docker-level
   upgrade actions (new sites/* directories, permission fixes,
   removed dependencies, etc.). Skip the bump if the new minor needs
   no docker-level changes from the prior baseline:
   - **Increment 3 docker-version flag files**, all currently at the
     same integer (e.g., `10` as of 2026-06-22):
     - `/docker-version` (repo root; codebase-side flag #1)
     - `/sites/default/docker-version` (codebase-side flag #2)
     - `/docker/release/upgrade/docker-version` (docker-side flag,
       becomes `/root/docker-version` inside container)
   - **Add a new `docker/release/upgrade/fsupgrade-<N>.sh` script**
     with the next sequential number `<N> = previous + 1`. Almost
     always a copy of the most recent prior fsupgrade with ~5
     substitutions of `<N>` and the prior-version reference (see the
     per-release-on-rel-branch section below for the substitution
     details). Body changes only when the new minor adds extra
     filesystem actions (new directories, file moves, etc.).
   - **Add the new script to `docker/release/Dockerfile`'s manifest
     in TWO PLACES** (easy to update one and forget the other --
     known footgun):
     - **COPY block (lines 280-291 currently):** add a new line
       `upgrade/fsupgrade-<N>.sh \` to the `COPY upgrade/docker-version + upgrade/fsupgrade-*.sh /root/` step
     - **chmod block (lines 294-304 currently):** add a new line
       `/root/fsupgrade-<N>.sh` to the `RUN chmod 500 /root/fsupgrade-*.sh`
       step (in-container path, no trailing backslash on the last line)
     - The `docker-version` file is in the COPY block but NOT the
       chmod block (it's a data file, not executable). Its content
       change auto-propagates via the existing COPY line; no
       Dockerfile edit needed for the bump itself.
   - Detection logic (already in place, no edit needed):
     `docker/binary/openemr.sh:495-506` compares
     `/root/docker-version` vs codebase's `${OE_ROOT}/docker-version`
     vs `${OE_ROOT}/sites/default/docker-version`; if root > sites and
     root == code, runs the bridge fsupgrade scripts.

**Validation before merging the master-bump PR:**

- `docker-validate-release-targets.yml` runs on PR; verify it passes
  (alignment check between version.php, release-targets.yml, and the
  Dockerfile).
- Spot-check swagger/openemr-api.yaml diff matches what you'd expect
  from the version bump (just version field, not other content).
- Spot-check the SQL skeleton file is non-empty and follows the prior
  bridge file's structure.

## Manual procedure: per-release-on-rel-branch (docker upgrade portion)

**Status:** the version.php / SQL / swagger / release-targets-bump
work is handled by the conductor automatically when releasing from a
rel branch (per the walkthrough in this gaps doc's "Quick context"
section + the conductor's mutators). The **docker upgrade machinery**
(3 flag files + a new fsupgrade script + a Dockerfile manifest line),
however, is NOT touched by the conductor. The same machinery that
master initializes at branch-cut time also needs to be **incremented
on each release from a rel branch IF the release introduces
docker-level upgrade actions.**

**Note on the first release after a cut** (e.g., 8.2.0 from rel-820,
or the historical 8.1.1-from-rel-810 case where 8.1.0 was
artifact-only): the cut-time prep already established the docker
upgrade flags at their initial state, so the FIRST release from the
branch doesn't strictly need this work — unless the new release
itself needs new docker-level upgrade actions over the established
baseline. Subsequent releases from the same rel branch need it
whenever upgrade actions change.

**Per-release-on-rel-branch docker upgrade steps** (in the release PR
on the rel branch, alongside any conductor-generated mutations).
**ALWAYS REQUIRED on every new docker version release** — this is
the auto-upgrade feature consumers depend on:

- Increment all 3 docker-version files together (`/docker-version`,
  `/sites/default/docker-version`, `/docker/release/upgrade/docker-version`).
- Add new `docker/release/upgrade/fsupgrade-<N>.sh` with the
  incremented number. **The script is essentially a copy of the
  most recent prior fsupgrade with ~5 substitutions:**
  - `# Upgrade number <N>` (header comment)
  - `# From prior version <X.Y.Z>` (header comment — the version
    being upgraded FROM, i.e., the most recently released prior
    version)
  - `priorOpenemrVersion="<X.Y.Z>"` (variable; sets
    `$form_old_version` for `sql_upgrade.php`'s chain walker)
  - `echo "Start: Upgrade to docker-version <N>"`
  - `echo "Completed: Upgrade to docker-version <N>"`

  Body is otherwise identical: ensure sites/* directories, clear
  smarty cache, fix permissions, run `sql_upgrade.php` per site
  with `$form_old_version` set from `priorOpenemrVersion`. The SQL
  upgrade chain in `sql_upgrade.php` walks forward from
  `$form_old_version`, so consumers upgrading across multiple
  docker-version steps (e.g., from docker-version 9 → 11) still
  get the full SQL upgrade chain applied sequentially.
- Add the new script's path to `docker/release/Dockerfile` in
  **both** the COPY block and the chmod block (see master-side
  step 7 above for the exact line locations + the easy-to-forget
  footgun).

**SQL upgrade script work** (parallel to docker upgrade machinery
but distinct — also always required per release, also needs the
cross-branch dance):

- **On the rel branch (e.g. rel-810):** add a new blank
  `sql/<JUST-RELEASED>-to-<NEXT-MINOR-OR-PATCH>_upgrade.sql` to
  prepare for the next release-prep cycle. Header is the long Comment
  Meta Language Constructs block copied verbatim from the most recent
  prior file; body starts empty (gets populated as fixes/migrations
  land between releases).

- **On master: the "weird" file-rename dance.** Master typically
  carries a "next-minor" bridge SQL file representing master's
  planned next release (e.g., if master is at 8.2.0-dev, it has
  something like `sql/8_1_1-to-8_2_0_upgrade.sql` as its placeholder
  for the eventual 8.2.0 release). When a rel branch releases an
  *intermediate* minor that didn't exist before, master needs to
  weave the new minor INTO its existing chain:

  1. Create a blank `sql/<JUST-RELEASED-PRIOR>-to-<JUST-RELEASED>_upgrade.sql`
     on master (same blank rel branch just created — needs to land
     on master too for chain integrity).
  2. **Rename master's existing next-minor bridge file** to reflect
     the new "from" version. E.g., if master had
     `sql/8_1_1-to-8_2_0_upgrade.sql` and rel-810 just released 8.1.2,
     master's existing file gets renamed to
     `sql/8_1_2-to-8_2_0_upgrade.sql`. The new blank file
     `sql/8_1_1-to-8_1_2_upgrade.sql` then sits "in front of" master's
     renamed file in the chain (chain walks 8.1.1 → 8.1.2 → 8.2.0
     via two files instead of one).

  **Note:** if no master next-minor bridge file exists yet (master
  hasn't been advanced past the previous minor — current state as of
  2026-06-22 with master at 8.1.1-dev), the rename half is skipped;
  just add the blank `sql/8_1_1-to-8_1_2_upgrade.sql` on master.

**Cross-branch propagation requirement** (load-bearing):

If a rel-branch release adds a new `fsupgrade-<N>.sh` script (or
bumps the docker-version files), the **same change must also land on
master** (and ideally any other live rel branch). Reason: each
branch's docker image carries its own copy of the fsupgrade chain
+ docker-version. Users upgrading from an older image to a newer
image rely on the receiving image to have every fsupgrade script
between the two docker-version values. If rel-810 ships
fsupgrade-11.sh but master's image still tops out at
fsupgrade-10.sh, a user upgrading from rel-810's 8.1.1 image to
master's image misses the 10→11 upgrade and the upgrade detection
short-circuits.

So the actual work surface for a docker-action-needing rel-branch
release is:

- On the rel branch (e.g. rel-810): 3 docker-version files bumped,
  new fsupgrade-N.sh added, Dockerfile two-block update.
- On master: same 3 docker-version files bumped, same fsupgrade-N.sh
  added (byte-identical), same Dockerfile two-block update.

These files are intentionally **not** in the byte-identical FILES_ALL
canary set (since version.php, OpenApiDefinitions, etc. legitimately
differ between master and rel branches by design). So the canary
doesn't catch a drift here. Cross-branch propagation is a manual
discipline — easy to forget.

**Open process question — when in the release cycle to do this work?**

The work is always required per docker version (see above), so the
question isn't "if" but "when." Three reasonable timings:

- **Right after each rel-branch release ships**: bump to N+1 + add
  empty fsupgrade-(N+1).sh on both branches immediately. Pro: state
  stays "ready to receive next release's upgrade actions" continuously;
  any commit that lands a docker-level change has a clear target file
  to populate. Con: bumps the docker-version flag before a next
  release is concretely planned.
- **At next release-prep time**: bump just before shipping the next
  release. Pro: timing aligns with other release-prep work (single
  PR coordinates everything). Con: easier to forget the cross-branch
  master sync under release-time pressure; any docker-level changes
  merged between prior release and this prep have no target file
  until the bump happens.
- **At new-rel-branch-cut time** (only relevant when cutting from
  master, e.g., rel-820 from master): the master-side cut already
  bumps everything; this is the natural moment for master's docker
  upgrade machinery to advance for the next minor's planning window.

In practice the three timings combine: the rel-branch's per-release
work happens at the release's own cadence; master's bumps need to
shadow rel-branch bumps for cross-branch consistency; new branch cuts
add their own bump moment on master.

Not resolving the precise rhythm now — left as an open question for
when the release-mechanism migration completes and the team has
experience with a few real release cycles. Whatever cadence gets
settled on should be documented in `RELEASE_PROCESS.md`.

**Historical worked example (originally scoped for a planned 8.1.1
release from rel-810; 8.1.x was abandoned so this bump never
executed, but the mechanics stand as a template for future patch
cycles):** at the time of writing, the docker-version was `10` on
both rel-810 and master, matching the most recent fsupgrade-10.sh
on both branches. A 8.1.1 ship would have needed the +1 bump and
new fsupgrade-11.sh on **both** branches per the steps above (since
docker upgrade actions are always done per docker version release —
this is how consumers get the auto-upgrade behavior). The
subsequent rel-820 → 8.2.0 cycle followed the same shape.

**Snapshot of currently-stale state (2026-06-22, pre-rel-820-cut):**

| File | Current value | Drift from expected |
|---|---|---|
| `version.php` | 8.1.1-dev | OK if 8.1.1 is the next planned master release; **but** rel-810 will also ship 8.1.1 — semantically conflicts. Probably should have been bumped to 8.2.0-dev when rel-810 was cut (missed manual step). |
| `OpenApiDefinitions.php` | 8.0.1 | Stale, two minor versions behind. Worth fixing during the rel-820 cut (or earlier). |
| `release-targets.yml` master row `docker_tags` | 8.1.1,dev | Matches version.php; would conflict with rel-810 if rel-810 also publishes 8.1.1. |

When the rel-820 cut work happens, address all three at once via this
checklist + the existing master-bump pattern.

## Decisions made (don't re-litigate)

- **Patch mechanism (`build-patch.yml`)** stays as emergent-patch escape
  hatch (zero-day hotfixes), not part of main release flow. Migrates with
  the rest of the release tooling but stays inert (no `openemr-tag`
  dispatch, no downstream wiring).
- **Byte-identity for release tooling** IS enforced (**decision reversed
  2026-07-07 via G15; release-mechanism surface added to
  the byte-identical manifest via G22 workstream 7**). G15 locked
  Option 2 (per-branch copies + byte-identical canary + auto-sync,
  same mechanism as the docker pipeline); G22's Phase 2 propagated
  the release-machinery files (`build-release.yml`,
  `build-release-on-tag.yml`, `build-patch.yml`, `tools/release/**`)
  onto the FILES_ALL manifest so drift across rel-820/810/800/704 is
  now canary-detected on master PRs and auto-synced. Original decision
  ("drift tolerated") preserved in the update log — see the
  2026-07-07 entry for the reversal rationale (G7 being the empirical
  driver: rel-810's stale `BranchVersionResolver` bit 8.1.1 prep and
  the cost of that discovery-at-release-time made the enforcement
  investment worthwhile).
- **Multi-row-per-branch IS supported** in `release-targets.yml`
  (decision reversed 2026-06-27 — see update log). Original framing
  was "one active version per rel branch" — older patches get
  superseded rather than maintained in parallel. Realized that
  doesn't work for the in-dev patch release case: when a rel branch
  enters dev mode for a new patch (e.g., rel-810 → 8.1.2-dev), the
  daily orchestrator still needs to publish the prior stable image
  (8.1.1) until the new dev actually ships. One row per branch
  can't express this — the row only targets one version at a time.
  Reversal landed via openemr/openemr#12656: validator's
  branch-uniqueness check (was check 3) removed; duplicate-
  docker_tag check (now check 3) retained because two rows pushing
  the same image:tag would race on Docker Hub. New optional
  `unreleased: true` row marker lets consumers skip placeholder
  rows while the validator still applies per-row checks for
  ready-to-flip-live confidence.

## Update log

- **2026-06-22**: Initial gaps doc created during release-mechanism
  orientation work. Captured G1-G5 plus the patch + byte-identity
  decisions. Pre-migration, pre-8.1.1.
- **2026-06-22**: Added master-side branch-cut manual procedure +
  snapshot of currently-stale state on master (version.php at
  8.1.1-dev, OpenApiDefinitions at 8.0.1, release-targets master row
  out of sync with rel-810's planned 8.1.1 release).
- **2026-06-22**: Added docker upgrade machinery (3 docker-version
  flags + fsupgrade script + Dockerfile manifest) to both the
  master-side cut checklist (step 7) and a new "Per-release-on-rel-
  branch" checklist for the recurring case. Identified the 3 flag
  file paths + detection logic in `docker/binary/openemr.sh`.
- **2026-06-22**: Corrected Dockerfile reference to note **two**
  blocks (COPY + chmod) that both enumerate fsupgrade scripts; both
  need updating per new script (easy-to-forget footgun). Added the
  cross-branch propagation requirement (rel-branch fsupgrade
  additions must also land on master, since each branch's image
  carries its own copy). Captured the open process question about
  WHEN to do this work (right-after-release vs at-next-prep, both
  with trade-offs).
- **2026-06-22**: Per Brady, clarified that docker upgrade actions
  are MANDATORY per docker version release (not conditional) — this
  IS the consumer auto-upgrade feature. Removed the "if no actions
  needed → skip" branch from the per-release procedure.
- **2026-06-22**: Per Brady, noted that new `fsupgrade-<N>.sh`
  scripts are essentially copies of the prior one with ~5
  substitutions of `<N>` and the prior-version reference. Body
  changes only when the new release adds extra filesystem actions.
  Documented the exact substitution list (header comment ×2,
  priorOpenemrVersion variable, two echo statements).
- **2026-06-22**: Captured the SQL upgrade script pattern: the long
  Comment Meta Language Constructs header is copied verbatim from
  the most recent prior file; new blank file added on the rel branch
  AND propagated to master per release. On master, the "weird thing"
  is the file-rename dance: if master has a next-minor bridge file
  (e.g., `8_1_1-to-8_2_0_upgrade.sql`) and a rel branch ships an
  intermediate minor (8.1.2), master adds the new blank
  `8_1_1-to-8_1_2_upgrade.sql` AND renames its existing bridge to
  `8_1_2-to-8_2_0_upgrade.sql` (the chain now goes via two files).
  Skipped when master has no next-minor bridge yet (current state
  as of 2026-06-22).
- **2026-06-22**: G3 investigated. `SqlUpgradeSkeletonMutator` is
  master-only (not in the `--scope=rel` mutator set) AND currently
  unwired (no workflow invokes `--scope=master`, per G4). So the SQL
  skeleton work is entirely manual today — corrected an earlier doc
  assumption that the rel-side conductor would handle it.
- **2026-06-22**: Added consolidated "Timing picture" section
  mapping each work item to (conductor vs manual) × (release time vs
  cut time). Distinguishes the two "cut time" contexts: per-release
  cut on an existing rel branch (SQL skeleton + next-dev bump) vs
  new-rel-branch cut on master (the big master-side checklist).
- **2026-06-22**: Per Brady, captured the "dev / next / latest are
  versions" Docker Hub model — those names are full versions on the
  Docker Hub presence, not just floating pointers. Documented the
  `openemr_version_ref` branch-tip-vs-tag-pin pattern that cycles
  per release. Added canonical 8.1.1 release sequence (P1-P8)
  capturing the full PR flow end-to-end including the two-stage
  release-targets master row updates (pre-release stage 2:
  docker_tags bump + ref to branch tip; post-release stage 3: ref
  to immutable tag).
- **2026-06-22**: Per Brady, extended the Docker Hub model with the
  slot-promotion pattern: `latest` / `next` / `dev` are at-most-one
  slots that shuffle on every release. When a rel branch ships:
  the branch promotes `next` → `latest` in its docker_tags; the
  previous `latest` holder drops it; `next` moves to the next
  upcoming-stable owner (a new rel branch if one exists, else
  master alongside `dev`). Refined P6 to capture the full
  multi-row shuffle (not just the ref pin switch).
- **2026-06-23**: Added G6 — demo_farm_openemr's `ip_map_branch.txt`
  production rows + `demoLibrary.source` flex-image mappings are
  manually maintained, no cross-repo sync from openemr/openemr's
  `release-targets.yml` + per-branch Dockerfile combos. Surfaced
  via concrete drift on cluster `five` (carried `flex-3.23-php-8.5`
  while pointing at v8_0_0_3, which is built on Alpine 3.22 + PHP
  8.4 per rel-800's Dockerfile). Closed by demo_farm_openemr#134.
  Captured the auto-generation vision (the recent flex-docker
  reorg was preparation for it) + manual procedural rule until
  automation lands.
- **2026-06-23**: Per maintainer, expanded G6's auto-generation
  vision to the full file. Goal is to derive the entire
  `ip_map_branch.txt` + `demoLibrary.source` from upstream
  openemr/openemr state, with a single hand-curated
  "Miscellaneous" section reserved for non-standard demos. Each
  existing section's derivation rule documented: production
  from the `latest`-tag-holder rel branch; up-for-grabs defaults
  to master; release demos from all rel branches in
  release-targets.yml; master demos one-per-supported-PHP-version
  from CI matrix; parked is a managed bench. Single bot script
  with multiple triggers (`openemr-tag`,
  `openemr-rel-cut`/`-update`, scheduled, manual dispatch). Bot
  never touches the misc section.
- **2026-06-23**: Decision locked — no multi-row-per-branch in
  `release-targets.yml`. Considered briefly (would support parallel
  version-line publishing from a single rel branch); deliberately
  not pursuing to keep the model simple. Recorded in decisions-made.
- **2026-06-27**: Reversed the no-multi-row decision via
  openemr/openemr#12656. The in-dev patch release case requires it:
  when a rel branch enters dev mode for a new patch (e.g., rel-810
  hits 8.1.2-dev after 8.1.1 ships), daily builds still need to
  publish the prior stable image (8.1.1) until the new dev ships.
  PR drops the validator's branch-uniqueness check, adds an
  optional `unreleased: true` row marker for placeholders (consumer-
  side skip), wires the orchestrator's skip filter, and adds an
  example unreleased row (second rel-810 entry with
  docker_tags: 8.1.0 + openemr_version_ref: v8_1_0 +
  unreleased: true) to wire up the mechanism without immediately
  publishing 8.1.0 daily images.
- **2026-06-30**: Added G12 — Patch-cycle bootstrap on rel-* requires
  manual SQL skeleton + docker scaffolding + master file-rename.
  Captures the broader scope of the cut-time-only P8 work in the
  canonical 8.1.1 sequence: any rel branch's `$v_patch` bump (between
  ships) needs coordinated mechanical edits across rel + master.
  Workstream 6 (PR #12697 in-flight, built on PR #12696's branch)
  introduces `.github/workflows/patch-prep-automation.yml` triggered
  on `push` to `rel-*` matching `paths: version.php` with resolver
  gating on actual `$v_patch` increment + `$v_tag == '-dev'`. Two
  coordinated ready-for-review PRs (mirroring workstream 2's
  branch-cut + workstream 3's release-finalize pattern). Mutator
  reuse from `DockerUpgradeScaffoldMutator` +
  `SqlUpgradeSkeletonMutator` (extended via new
  `MutatorContext::$fromVersion` field — back-compat) plus 2 new
  mutators (`MasterSqlPatchBridgeMutator` +
  `PatchPrepReleaseTargetsMutator`). Together with workstreams 2
  (cut) + 3 (ship), this closes the full release-lifecycle
  automation surface. Cross-referenced from P8 in the canonical
  sequence.
- **2026-07-05**: G13 discovered + closed same session during 8.2.0
  dispatch shake-out. `derive-prev-release` for target 8.2.0 was
  returning 8.1.0 — a tag that exists (annotated v8_1_0) but a
  release that was SKIPPED (not in
  website-openemr/data/releases.json). Root cause: resolver walked
  tags without consulting the shipped-versions manifest. Landed
  manifest-aware behavior in openemr/openemr#12769 (master) + #12770
  (rel-820 backport), with follow-up #12771/#12772 fixing a secondary
  bug (annotated-tag filter dropping historic lightweight tags like
  v8_0_0 → walk-then-filter produced null → synthesized prev-minor
  fallback returned 8.1.0 anyway). Also clarified permanently that
  `release-targets.yml`'s `unreleased: true` marker is TRANSIENT
  (clears once next release supersedes the placeholder) — any code
  needing a durable "was-this-released" signal should consult
  data/releases.json instead.
- **2026-07-05**: G14 discovered + closed same session. Byproduct of
  validating G13's fix. Even with `prev_release=8.0.0` correctly
  computed, openemr/website-openemr#164 stayed CONFLICTING because
  the docs branch had been committing on top of the previous branch
  state each dispatch and history diverged from master indefinitely.
  Three cascading PRs on openemr/website-openemr: #174 (initial
  reset-manifest-from-master, later subsumed), #175 (rebase-per-
  dispatch structural fix), and #176 (restore branch-ref fetch so
  `--force-with-lease` baseline works). Post-merge dispatch produces
  a single-commit docs branch rooted at master's current HEAD; PR #164
  becomes MERGEABLE with a clean single-hunk diff (adds 8.2.0 DRAFT
  entry only).
- **2026-07-05**: End-to-end verification of the release-prep
  `workflow_dispatch` path against rel-820. Full chain fired
  cleanly: release-prep on rel-820 → derive-prev-release with merged
  fixes returns `8.0.0` → dispatches openemr-rel-update to all three
  consumers → website-openemr's release-docs.yml regenerates PR #164
  against the correct 0.0.0 → 8.2.0 window (930 PRs from
  v8_0_0..HEAD = 1508 total commits less #173's bot-filter drops).
  The `workflow_dispatch` inputs to watch: `--ref rel-820` +
  `--field force-dispatch=true` are both required; without either
  the workflow rejects or short-circuits. Confirmed the pattern is
  safe (no release-side effects — `finalize` job is gated on
  pull_request.merged, unreachable from workflow_dispatch).
- **2026-07-05**: openemr/website-openemr release-docs consumer had
  a parallel workstream landed same day: 8.0.0-download-page cleanup
  (#167), /releases/ Checksums column + backfill (#168), dispatch-
  managed URL derivation for /downloads/ (#169), version-agnostic
  install/upgrade wiki defaults (#170), drop per-release install/
  upgrade page generation (#171), filter [bot] acknowledgements
  (#172), release-notes bot filter hybrid (#173 — keeps composer/npm
  dependabot bumps per #136 intent, drops docker-image bumps
  identified by openemr/openemr's dependabot.yml groups + path
  patterns). Recorded here for cross-reference; ancillary to the
  release-mechanism migration but relevant for the "what does the
  docs PR contain now" surface area.
- **2026-07-08 to 2026-07-09**: 8.2.0 shipped end-to-end. First real
  production use of the migrated release mechanism for a public
  release (rel-820 → v8_2_0 tag → docker fanout → website updates
  → docker hub README push). Ship was blocked or degraded by six
  new gaps discovered live during the run:
  - **G16** (conductor overshoots to next patch): #12767 mis-titled
    "finalize 8.2.1", release-prep #12843 opened for 8.2.1, website
    #179 opened for 8.2.1 release-docs. All three closed or
    corrected manually. Root cause is one conductor bug; single fix
    eliminates all downstream symptoms.
  - **G17** (redundant `push: tags` trigger on
    docker-build-release): caused a benign double-build of
    `openemr/openemr:8.2.0` (tag-push + orchestrator-fanout).
    Content identical; no correctness impact, but two paths to the
    same output complicate future debugging.
  - **G18** (no `concurrency:` group on docker-build-release):
    surfaced by G17's double-build but a latent race for any two
    concurrent invocations against the same branch.
  - **G19** (raw.githubusercontent.com 429 + misleading error):
    rel-820 fanout failed with `##[error]The ref likely doesn't
    exist`. Actual cause was HTTP 429 rate limit from the fanout's
    four parallel version.php fetches (plus prior validate-loop
    fetches). Manual rerun ~20 min later succeeded, unblocking
    `latest` promotion to 8.2.0.
  - **G20** (openemr-tag missing prev_release): 8.2.0's FINAL
    release-docs regeneration skipped acknowledgements + release-
    notes generation because prev_release was empty on the
    openemr-tag dispatch payload. Recovered manually via a
    `workflow_dispatch` on release-docs.yml supplying
    prev_release=8.0.0.
  - **G21** (no layout links to acknowledgements/release-notes):
    even after G20 is fixed, no /releases/ or /downloads/ layout
    links to these per-version pages. Users can't discover them
    via normal navigation.
  Also affirmed as by-design (not gaps): manual maintainer DRAFT-
  flip on release-docs PRs (intentional review gate); release-docs
  PRs going stale across subsequent release cycles (a one-off from
  the 8.1.0 prerelease test — pattern is to close superseded /
  aborted release-docs PRs).
  End state (2026-07-09): 8.2.0 is fully shipped and consistent
  across openemr/openemr (v8_2_0 tag + release assets +
  CHANGELOG.md landed on rel-820 via #12844 and master via #12845),
  Docker Hub (`openemr/openemr:8.2.0` + `latest`; `next` promoted
  to master's 8.3.0-dev; Docker Hub README pushed reflecting new
  slot state), website-openemr (`data/releases.json` has 8.2.0
  FINAL entry via #164), and demo_farm_openemr (via #169). The
  changelog is a repo-only doc; the website does not surface
  `CHANGELOG.md` (repo diff of relevant Hugo layouts contains no
  changelog references).
- **2026-07-09**: G20/G21 refined + G22 added after design
  discussion on release-notes surface trim. Two triggers:
  - Manual `workflow_dispatch` on `release-docs.yml` supplying
    `event=openemr-tag` + `prev_release=8.0.0` STILL skipped
    acknowledgements + release-notes generation. Root cause is
    deeper than "openemr-tag emitter omits prev_release" — the
    website-openemr side actively STRIPS `prev_release` at the
    envelope layer: `dispatch.schema.json` doesn't list it in the
    openemr-tag event's properties, and `inputs-to-envelope.jq`
    doesn't pass it through for that event. Three-place fix
    required (schema + jq + openemr-side emitter).
  - GitHub Release body for `v8_2_0` measured at 794 lines with
    ~224 (~28%) dependabot/`[bot]`/`bump` noise, including many
    consecutive `openemr-images group across 1 directory` bumps
    that #173 was designed to filter out — but the filter only
    applies to the website's `gen-release-notes.php`, not to the
    GitHub Release body or the repo's `CHANGELOG.md`.
  Design (locked with maintainer 2026-07-09): GitHub Release
  body is the source of truth for release notes on the FINAL
  cut; repo `CHANGELOG.md` should carry the same filtered
  content; the website's per-version release-notes page is
  redundant and should not land on master post-tag. Website's
  release-notes preview stays useful during rel-cut/rel-update
  DRAFT PR cycles for maintainer review. Acknowledgements
  remains distinct on the website (contributor call-outs not
  duplicated on GitHub Release).

  Gap re-shape:
  - **G20 narrowed:** three-place fix (schema + jq + emitter)
    still needed to unblock the tag-path generation flow, but
    only acknowledgements need to LAND on master after the fix.
    release-notes generation on openemr-tag event should be
    skipped (or its output deleted before commit-push) so the
    website's master doesn't accumulate a redundant surface.
  - **G21 narrowed:** downloads/releases layout links to
    `github.com/openemr/openemr/releases/tag/v_M_m_p` for notes
    + `/acknowledgements/<version>/` on website for
    contributors.
  - **G22 (new):** port #173's dependabot filter algorithm to
    apply to both openemr/openemr's `CHANGELOG.md` generation
    and the GitHub Release body generation. Sequencing: G22
    lands BEFORE dropping website release-notes visibility;
    until then the website surface is the higher-quality
    version.

  Immediate 8.2.0 workaround for missing content/acknowledgements/
  8.2.0.md and content/release-notes/8.2.0.md: fire
  `openemr-rel-update` workflow_dispatch instead of
  `openemr-tag` — that event schema HAS `prev_release`, both
  generators run, resulting draft PR gets merged. Merges the
  release-notes too (temporarily accepted — will be removed
  when G22 + G20's companion workflow change land).
- **2026-07-09**: G23 discovered during the openemr-rel-update
  recovery dispatch. The recovery run completed successfully
  and both generators produced content, but `workflow:upsert-pr`
  reported success while actually NOT opening a new draft PR.
  Root cause: `gh pr view "$BRANCH"` matched merged PR #164 (the
  original 8.2.0 release-docs PR) → task ran `gh pr edit #164` on
  it → the merged PR silently ignored the intended new-PR-create.
  Force-pushed branch content sat unattached until manual PR
  create (#181). Independent of G20's schema chain — surfaces on
  ANY post-merge regen of a release-docs branch. Fix is state=open
  filter on the pr view guard.
- **2026-07-09**: G24 added. `content/demo/_index.md` on
  website-openemr hardcodes the current-stable version in three
  places (H1 heading + main demo table row + portal demo table
  row). Manual bump 8.0.0 → 8.2.0 landed via #183. Skipped 8.1.0
  because that was a prerelease-only cut, not public. Automation
  design captured: prefer render-time Hugo shortcode reading
  `.Site.Data.releases` over dispatch-time workflow edit.
- **2026-07-09**: G21 acknowledgements half SHIPPED via
  openemr/website-openemr#182.
- **2026-07-09**: G21 release-notes / changelog half CLOSED as
  won't-do (during #184 review). No dedicated changelog surface
  on the public site — the existing "Release notes (GitHub)"
  link on the downloads/releases layouts is sufficient. Website's
  release-docs DRAFT PR keeps generating per-version release-
  notes markdown for maintainer preview during development, not
  surfaced on public master. G22 remains the follow-up to make
  the two upstream surfaces (GitHub Release body + repo
  `CHANGELOG.md`) high-quality on their own.
- **2026-07-09**: G25 added. `Copilot` appears as a contributor
  in 8.2.0's generated acknowledgements page
  (`- Copilot (16 commits)`) because the existing #172 `[bot]`
  filter doesn't catch it — Copilot's commit author string is a
  bare `Copilot` with no `[bot]` marker. Fix: extend the
  acknowledgements author blocklist to a hand-curated list
  covering non-`[bot]` non-humans (Copilot + future LLM
  assistants + IDE tools).
- **2026-07-09**: G26 added. openemr-devops's Release
  Announcements (drafts) workflow failed on the v8_2_0 tag-push
  cascade because `arduino/setup-task@v2` made unauthenticated
  GitHub API calls that hit the shared-IP anonymous rate limit.
  Failure recovered via workflow rerun (rate limits reset
  hourly). Permanent fix: bump to v3 + wire `repo-token:
  ${{ secrets.GITHUB_TOKEN }}` so API calls are authenticated.
  Same action bump pending on website-openemr (#165) and
  needs audit on demo_farm_openemr + website-openemr-files.
- **2026-07-09**: G27 added. After G26's rerun succeeded, the
  rendered announcement drafts across all 6 channel templates
  (chat / facebook / forum / linkedin / mail / x) plus
  step-summary revealed content/style issues that need a
  per-template review pass. Placeholder gap; specific per-
  template diffs to be captured as the maintainer works
  through each channel.
- **2026-07-10**: G28 added. Captured a two-conductor-PR
  ordering hazard first surfaced during 8.2.0 shipping: the
  master-side finalize PR is auto-opened during the
  release-prep phase with preview content, then must be
  auto-updated one more time by the conductor after the
  rel-branch release-prep PR merges + tag is created. Only
  after that post-tag update reflects the actual shipped
  state is the finalize PR safe to merge. Nothing in the
  current UI or workflow surface signals "wait for the
  post-tag update" — a maintainer could merge the pre-
  shipping preview onto master. Preferred fix: open the
  finalize PR in `draft: true` and flip to
  ready-for-review in the post-tag auto-update event
  (matches release-docs draft-gate pattern; no branch-
  protection changes needed). Also functions as a natural
  guard rail for G16 overshoot cases.
- **2026-07-10**: G17 + G18 opened as openemr/openemr#12862
  (single-trigger + concurrency block on
  docker-build-release.yml). Byte-identical-enforced file,
  so master merge auto-syncs to rel-820, rel-810, rel-800,
  rel-704 via sync-byte-identical.yml.
- **2026-07-11**: G20 SHIPPED as a coordinated three-repo
  change: openemr/openemr-devops#855 (canonical schema),
  openemr/website-openemr#189 (envelope schema + jq + fixtures),
  openemr/openemr#12887 (vendored schema + emitter + tests +
  fixtures). All three add `prev_release` to the `openemr-tag`
  event's `tagData` block; the openemr side's `release-prep.yml`
  now derives it via `derive-prev-release.php` and passes it to
  `dispatch.php`. Fixtures across all three repos also updated
  from `8.1.0 / v8_1_0 / rel-810` to `8.2.0 / v8_2_0 / rel-820`
  since 8.1.0 was cut as a prerelease and skipped -- never
  publicly released, so referencing it as the canonical example
  read as if a shipped 8.1.0 existed. Recovery for 8.2.0's own
  acknowledgements + release-notes was handled out-of-band via
  openemr/website-openemr#181; this ships the fix prospectively
  from the next release forward.
- **2026-07-11**: G19 SHIPPED via openemr/openemr#12883. Switched
  three anonymous `raw.githubusercontent.com` version.php fetches
  (one in `docker-build-release.yml`, two in `docker-validate-
  release-targets.yml`) to authenticated `gh api` calls, and
  distinguished HTTP 404 from any other failure in the error
  path. CodeRabbit review caught the second file needing the same
  treatment and the follow-up commit landed together with the
  primary. `docker-build-release.yml` auto-syncs to the four rel
  branches via `sync-byte-identical.yml`.
- **2026-07-11**: G23 SHIPPED via openemr/website-openemr#187.
  `workflow:upsert-pr` now filters `gh pr list --head "$BRANCH"
  --state open` and captures the PR number explicitly, so a
  post-merge branch regeneration (e.g., the 2026-07-09 8.2.0
  acknowledgements-recovery dispatch that was silently absorbed
  by the merged #164 → salvaged manually as #181) now opens a
  fresh draft PR instead of no-op'ing `gh pr edit` on the
  merged one.
- **2026-07-10**: G26 SHIPPED via openemr/openemr-devops#854
  (6 workflows) + openemr/website-openemr#188 (2 workflows;
  supersedes dependabot #165 which was auto-closed on merge).
  arduino/setup-task bumped v2 → v3 everywhere the release
  path uses it, and `repo-token: ${{ secrets.GITHUB_TOKEN }}`
  wired on all openemr-devops usages (website usages already
  had it). Anonymous GitHub API rate limit exposure that
  failed release-announcements on the v8_2_0 tag-push cascade
  is now closed on the token-authenticated 5000/hr budget.
  Node 20 deprecation warning on the action's runtime also
  cleared as v3 is Node 24 native.
- **2026-07-10**: G25 SHIPPED via openemr/website-openemr#186.
  Extended the acknowledgements author-drop rule beyond
  `[bot]`-suffix to a hand-curated exact-match blocklist for
  non-`[bot]` non-humans. Initial blocklist: `Copilot`. Filter
  method renamed `filterBots()` → `filterAutomatedAuthors()`.
  Prospective fix; already-landed 8.2.0 acknowledgements page
  keeps the Copilot line until a separate touch-up or
  re-dispatch runs.
- **2026-07-10**: G24 SHIPPED via openemr/website-openemr#185.
  Render-time Hugo shortcode approach chosen: new
  `layouts/shortcodes/current-stable-version.html` reads
  `data/releases.json`, filters for FINAL, sorts descending,
  returns highest as a plain string; `content/demo/_index.md`'s
  three hardcoded `8.2.0` references replaced with the
  shortcode. Prerelease-only versions ignored (status != FINAL),
  empty fallback on no-FINAL rather than a hardcoded default.
  Manual bump-on-ship (3 hand-edits per cycle, previously via
  #183) retired.
- **2026-07-10**: G16 SHIPPED via openemr/openemr#12868 (master)
  + #12872 (rel-820 backport, patch-id parity verified). Doc
  catch-up landed as a prerequisite via #12871 so #12872 could
  cherry-pick cleanly. CodeRabbit review caught (a) branch/
  version.php major-minor consistency check as defense-in-depth,
  and — round 2 — (b) the value-vs-assignment ambiguity in my
  first-pass `-z "${TAG}"` guard: empty TAG can mean either
  "assignment absent from version.php" (parser drift, should
  error) OR "assignment present with empty value" (the normal
  shipped state, should skip cleanly). Fixed by replacing the
  value-emptiness check with a separate `grep -qP` presence
  probe for the assignment line. Bug was one grep away from
  breaking G16 in reverse -- would have caused `exit 1` on any
  push to rel-820 in its current shipped state.
- **2026-07-10**: G17 + G18 SHIPPED via openemr/openemr#12862.
  CodeRabbit review during PR life caught that the concurrency
  key should include `inputs.docker_tags` in addition to
  `github.ref` — otherwise multi-row-per-branch entries (an
  rel-* branch with both a stable-tag row and an `unreleased:
  true` next-version row in release-targets.yml) would queue
  behind each other despite pushing different registry tag
  pointers. Follow-up commit corrected the key and expanded
  the inline rationale. Companion doc update to
  RELEASE_PROCESS.md step 12 (dropping the obsolete "each rel
  branch's docker-build-release.yml also fires on its own
  `push: tags: ['v*']`" clause) bundled into the same PR.
  sync-byte-identical.yml will now open four propagation PRs
  (rel-820, rel-810, rel-800, rel-704); merging each carries
  the trigger+concurrency change onto the corresponding rel
  branch.
- **2026-07-10**: `docs/RELEASE_PROCESS.md` "What each PR
  contains" + Phase 4 title/intro updated via
  openemr/openemr#12863 to document the four-step bot-created
  PR sequence — conductor → finalize-on-master → changelog PRs
  → docs. Minimal-scope patch; the ship-release description
  is intentionally left unchanged (the current ship-release
  workflow behavior for the finalize + changelog PRs is not
  yet documented, and will be settled when the corresponding
  gaps are addressed). Two layouts touched:
  `layouts/section/downloads.html` adds an `Acknowledgements`
  `<li>` on the current stable release's "What's in this release"
  list; `layouts/section/releases.html` adds an inline
  `notes | acknowledgements` link in each row's Release notes
  cell. Both gate on `site.GetPage "/acknowledgements/<version>"`
  so pre-mechanism releases without a generated acknowledgements
  page stay quiet — no broken links or empty rows. 8.2.0 is the
  first version to surface an acknowledgements page via this
  path (content landed via #181's recovery dispatch). G21's
  release-notes half stays open pending G22 (upstream filter
  alignment).
- **2026-07-11**: G28 SHIPPED on master via openemr/openemr#12889
  and (after force-push re-do post-#12892) SHIPPED on rel-820 via
  openemr/openemr#12891 with byte-identical patch-id parity
  (`73914f4d001c2edbb51b774cd8bd13974baa8bbd` on both). Also
  carries a RELEASE_PROCESS.md two-phase-lifecycle doc update
  (Finalize-on-master PR section, one-shot-vs-continuous
  responsibility table, Phase 4 step 2) so the draft-preview
  vs post-tag-ready-for-review distinction is documented
  where maintainers will look. Investigation-narrative for
  how the G16 gate compounded the ordering hazard is in G28's
  "Actual fix" section above; not repeated here.
- **2026-07-11 -> 2026-07-12**: G20 rel-820 drift caught + fixed
  in the middle of G28's rel-820 backport work. G20 (#12887)
  had landed on master ~24h earlier but no rel-820 backport had
  been opened, and it would have silently repeated the 8.2.0
  acknowledgements-skip on the next 8.2.x ship. Fix: opened
  #12892 with byte-identical patch-id
  (`1bb7b0be1ee60d7c249a11d62322c41c45b84d3e`), landed 2026-07-12.
  Follow-up gap noted: release-mechanism files (`release-prep.yml`,
  `tools/release/**`, contract schemas, dispatch fixtures) aren't
  under byte-identical drift enforcement yet -- that surface will
  join `.github/docker-byte-identical.yml`'s manifest as part of
  the release-mechanism migration from devops. In the interim,
  keep manual cross-branch propagation the discipline.
- **2026-07-12**: 8.1.0 fixture-drift cleanup SHIPPED on both
  master (openemr/openemr#12893) and rel-820 (openemr/openemr#12894),
  byte-identical patch-id parity `02fa2f1c2926e1074531e9d5d727a611ee00823f`.
  #12887's fixture-update pass only touched the openemr-tag
  goldens + good-tag*.json; #12893 sweeps the remaining
  rel-cut / rel-update / docs-binaries goldens + their
  good-/bad-* fixture JSONs + parallel DispatchDataBuilderTest
  cases from 8.1.0/rel-810 to 8.2.0/rel-820/v8_2_0. Not
  touching BranchVersionResolverTest -- its 8.1.0 refs exercise
  the load-bearing skipped-8.1.0 manifest-filter behaviour.
  With this landed, master and rel-820 have zero drift in the
  release-mechanism file surface again.
- **2026-07-12**: G22 "Changelog surface early-migration slice"
  PRs 1-3 SHIPPED, plus a pre-PR-4 refactor. The slice
  consolidates the changelog content across all three surfaces
  (website release-notes / codebase CHANGELOG.md / GitHub Release
  body) into one generator in openemr/openemr, ports the website
  filter forward, and retires the redundant surfaces. Preparatory
  infrastructure done in three PRs: openemr/openemr#12896 (rename
  docker-byte-identical.yml -> byte-identical.yml), #12904 (glob-
  pattern support in the validator + sync scripts, extracted
  shared lib), #12910 (12 new entries in byte-identical.yml
  adding the release-mechanism surface -- release-prep.yml,
  tools/release/**, mutator classes, tests, PR body templates,
  setup-php-composer composite). PR 3 required in-flight follow-
  up #12915 to pivot the 12 entries from bare-string to object
  form with per-entry `exclude-branches:` (rel-800 and rel-704
  lack the composer autoload topology to carry 60 release-
  mechanism PHP files -- phpstan + isolated-tests + composer-
  require-checker failed on the auto-sync PRs). Object-form
  validation surfaced two consecutive workflow yq bugs, #12916
  (object entries dumped as raw YAML splat in `add-paths`) and
  #12920 (paths extracted but not filtered by target branch) --
  same root cause: the workflow's inline yq expression duplicated
  the sync script's `read_manifest_entries` + `filter_by_branch`
  logic in `lib/glob-expand.sh` and drifted from it. Motivated
  the pre-PR-4 refactor #12924, which extracts manifest parsing
  into `.github/scripts/list-manifest-paths.sh` (a shared driver
  over the existing lib functions) with 10 new BATS cases at
  `tests/bats/ci-scripts/list-manifest-paths/` -- first regression
  coverage on the workflow-side manifest-parsing path. Sync PRs
  #12921/#12922/#12923 landed the release-mechanism surface +
  object-form manifest across rel-820/rel-800/rel-704. PRs 4-6
  still pending: actual move of ChangelogGenerator + friends from
  devops -> openemr, devops build-release.yml rewire to section-
  extract from the moved CHANGELOG.md, retire of website's
  gen-release-notes.php. Other ancillary landed: #12901/#12902/#12903
  (rel-branch orphan cleanup after PR 1's rename hit a sweep-logic
  gap in sync), #12905 (rel-820 stale-refs cleanup for master-only
  files with references to the pre-rename manifest name), #12906
  (sync workflow RUNNER_TEMP hotfix after PR 2 added a script
  dependency), #12907/#12908/#12909 (auto-sync propagation of PR 2's
  shared lib to rel branches). Two significant new discoveries
  from this window captured as follow-up: sync script's rename-
  sweep gap on manifest-file-rename cases (rare; documented inline
  in the sync script for the next occurrence); master's byte-
  identical machinery + sync + validator NOT currently covering
  the sync-byte-identical.* + BATS test files (per-file rationale
  in the manifest's "Intentionally NOT in this list" block).
- **2026-07-13**: G22 PR 4 SHIPPED as coordinated pair
  openemr/openemr#12925 + openemr/openemr-devops#857 (landed same
  day to avoid the "release cut in the gap" window). Openemr side:
  moved GitHubApi + ChangelogGenerator + CompatibilityDeriver +
  CompatibilityNotesRenderer from devops into openemr's
  tools/release/src/, plus the two bin wrappers. Ported the four
  private static filter methods (isNoise / isDockerBump /
  isNoOpVersionBump / scopeOf) from website-openemr's
  ReleaseNotesGenerator into openemr's ChangelogGenerator, applied
  as a filterNoise() pre-step in generate(). Fixed compare-link:
  new compareLinkOverride parameter renders vPREV...vNEW
  (aspirational immutable-tag URL) while the git-range API call
  still enumerates from a ref that exists (rel branch at release-
  prep, target tag post-tag). Wired new ChangelogMutator at
  tools/release/src/Mutator/ChangelogMutator.php (autoload-dev
  alongside its dep chain, preserving Mike's OpenEMR\Release\
  dev/prod split) into ReleasePrepCommand's default lists via
  class_exists()-guarded FQCN reference (whitelisted in
  .composer-require-checker.json). 20 isolated
  ChangelogGeneratorTest cases + 8 ChangelogMutatorTest cases.
  Three rounds of CR fixes: preg_replace_callback for backref-safe
  section replacement, Psr\Clock\ClockInterface injection for
  rerun-idempotent dates, escapeMarkdown() +
  sanitizeGitHubUrl() to prevent Markdown injection via
  contributor-controlled PR titles / area labels / advisory
  summaries. Devops side: retired changelog-pr.php + its Taskfile
  entry + its build-release.yml step (the two post-tag PRs it
  opened are supplanted by ChangelogMutator, which writes CHANGELOG.md
  on both the release-prep PR and the release-finalize partner PR).
  Auto-sync PR #12926 propagated the 10 new files to rel-820;
  rel-800 + rel-704 correctly no-op'd (object-form
  exclude-branches filter from #12915). Follow-up #12927 added the
  ChangelogMutator whitelist entry to rel-820's
  .composer-require-checker.json manually — that file isn't in
  the byte-identical set, so the sync PR didn't carry it and
  require-checker was failing on rel-820. New PR 7 added to the
  slice plan: retire src/Common/Command/CreateReleaseChangelogCommand.php
  (Stephen Nielson's older milestone-driven Guzzle-based helper,
  374 lines) after PR 6 so we've fully cut over. Live gh-api smoke
  test against real v8_2_0...rel-820 range exercised the full
  mutator end-to-end (prev-tag resolution, range-head fallback,
  aspirational URL, prepend behavior).
- **2026-07-13** (later): G22 PR 8 SHIPPED as
  openemr/openemr#12928 (master) + openemr/openemr#12933
  (coordinated rel-820 config-file ports for
  .composer-require-checker.json whitelist +
  .codespell-ignore-words.txt "deriver" entry -- neither file is
  in the byte-identical set, so #12928's auto-sync PR
  openemr/openemr#12932 needed #12933 landed first to pass CI).
  Resequenced 2026-07-13 to land BEFORE PR 5 (compat-gap window:
  PR 5's section-extract would have pulled CHANGELOG entries
  missing the Minimum-supported-versions block for 8.2.1+ if the
  mutator wasn't in place). Content: CompatibilityMutator at
  tools/release/src/Mutator/CompatibilityMutator.php (autoload-dev
  alongside CompatibilityDeriver + Renderer deps), materializes
  rel branch's ci/ compose files via git ls-tree + git show per
  file (not git archive -- .gitattributes marks ci/ as
  export-ignore, correctly, but that means archive silently
  produces an empty tarball). Wired AFTER ChangelogMutator on
  both scopes via the same class_exists()-guarded FQCN pattern
  (refactored appendOptionalReleaseMutators() to loop over an
  FQCN array). Fixed CompatibilityNotesRenderer::inject()
  non-idempotence (CR round-2 finding from PR 4), then CR round-1
  on #12928 caught a worse variant: my initial strip regex was
  unscoped, so on a multi-release CHANGELOG the strip deleted the
  OLDER release's compat block. Landed fix scopes the strip to
  the FIRST ## section only. Also fixed a latent bug in
  ChangelogMutator noticed while planning PR 8: release-prep.yml's
  rel-scope invocation didn't pass --rel-branch, so
  $context->relBranch was null on rel scope and
  ChangelogMutator::resolveRangeHead() would throw on the first
  real 8.2.1 release-prep run. Workflow fix passes --rel-branch
  on rel scope too. Live smoke test against real rel-820's ci/
  produced exactly the shape 8.2.0's committed entry has (PHP
  8.2+ / MariaDB 10.6+ / MySQL 5.7+ + tested-CI-matrix link).
  With PR 8 landed the compat-gap window is closed and PR 5
  (devops section-extract) is unblocked.
- **2026-07-13** (even later): G22 PR 5 SHIPPED as
  openemr/openemr-devops#858. Deleted ChangelogGenerator +
  CompatibilityDeriver + CompatibilityNotesRenderer +
  changelog.php + derive-compatibility.php from devops; GitHubApi
  stays (preflight.php + PreflightChecker still consume it, will
  migrate in a future PR). New
  tools/release/bin/extract-changelog-section.php is a 60-line
  Symfony Console CLI that reads openemr's CHANGELOG.md and
  writes one version's `## [X.Y.Z]` section to
  release-output/changelog.md. Since ChangelogMutator +
  CompatibilityMutator (PR 4 + PR 8) both bake into that section
  (filtered PR list + Minimum-supported-versions), the extract
  carries everything in one pass. Taskfile: dropped `changelog:`
  + `compatibility:`, added `changelog:extract`.
  build-release.yml: replaced the two steps (task
  release:changelog + task release:compatibility) with one
  extract step; no more GH_TOKEN or gh api calls in the changelog
  path (everything reads from the local openemr checkout).
  Cleaned up dead `base_ref` end-to-end: removed from
  build-release.yml's input declarations + build-release-on-tag.
  yml's "Derive base_ref from previous release" step. Byte-
  comparison parity: extracted 8.2.0 section = 792 lines / 83.6KB,
  matches the ~794 lines measure of 8.2.0's live GitHub Release
  body -- since 8.2.0's CHANGELOG.md was written by pre-PR-4
  devops's own ChangelogGenerator, extract IS byte-identical to
  what devops's changelog.php would produce today for 8.2.0.
  8.2.1+ will have the noise filter applied via mutator, which
  is the intended semantic improvement of the whole slice.
  CR round-1 fix (shell-metachar injection risk on
  VERSION='inputs.version') routed the value through an env var.
  New PR 10 added to the slice plan: update openemr's
  docs/RELEASE_PROCESS.md to describe the new mutator-driven
  flow and drop references to the retired paths. Belongs after
  PR 7 so the doc doesn't describe paths that still technically
  exist somewhere in the tree.
- **2026-07-14**: G22 PR 6 SHIPPED as
  openemr/website-openemr#190. Retired website's release-notes
  generator (gen-release-notes.php + ReleaseNotesGenerator.php +
  tests + fixtures + Taskfile task). Workflow "Generate release
  notes" step replaced with a "Remove stale per-release
  release-notes page" scrub matching the pattern already in place
  for the retired install/upgrade pages -- targets
  $PUBLISH/content/release-notes/$VERSION.md for the current
  dispatch's version only, so 8.2.0's live page at
  openemr.org/release-notes/8.2.0/ stays grandfathered.
  AcknowledgementsGenerator + acknowledgements page untouched.
  Follow-up not in the PR: replace 8.2.0's static page with a
  redirect to https://github.com/openemr/openemr/releases/tag/v8_2_0
  for uniform user experience with 8.2.1+ (no per-version page).
  Slice now 7 of 10 SHIPPED; remaining: PR 7 (retire
  CreateReleaseChangelogCommand), PR 9 (fixture regression), PR 10
  (RELEASE_PROCESS.md rewrite, depends on PR 7).
- **2026-07-14** (later): G22 PR 7 SHIPPED as
  openemr/openemr#12964. Deleted CreateReleaseChangelogCommand
  (Stephen Nielson's 374-line Guzzle-based milestone helper;
  predates the migration, fully redundant with the
  ChangelogGenerator + ChangelogMutator flow). Also removed the
  file's `.github/byte-identical.yml` entry, pruned 66 stale
  phpstan-baseline entries across 17 baseline files (via awk
  block-filter), and lowered two fatal-baseline-caps
  (method.notFound 138->137, variable.undefined 509->508) in the
  same commit -- caps only go down per the caps contract. No live
  callers of `openemr:create-release-changelog` grepped anywhere
  in the tree; no tests referenced the class. 19 files changed /
  706 deletions net. Sync workflow propagates the file deletion +
  manifest update to rel-820 (excluded from rel-800 + rel-704 per
  the object-form filter). Slice now 8 of 10 SHIPPED; remaining:
  PR 9 (fixture regression) and PR 10 (RELEASE_PROCESS.md rewrite,
  now unblocked).
- **2026-07-22**: G29 SHIPPED as openemr/website-openemr#207.
  release-docs.yml gained a `Flip docs PR out of draft (openemr-tag
  only)` step: locates the docs PR by branch, flips it via
  `gh pr ready`, posts a signal comment. Idempotent on re-fire
  (isDraft-guarded); skipped in test-mode dispatches. workflow:upsert-pr
  task also drops the `(DRAFT)` title suffix on `openemr-tag`. Closes
  RELEASE_PROCESS.md automation gaps step 9 and completes Phase 3c of
  the release-mechanism migration (see migration doc phase table row
  3 for the full Phase 3 shipping picture, and openemr/openemr#13108
  for the RELEASE_PROCESS.md sweep closing the parallel table row).
  The original design constraint noted at openemr-devops#761 ("must
  fire BEFORE ship-release dispatch since `openemr-tag` is post-
  conductor-merge and too late for preflight") no longer applied
  post-Phase-3b — the wait moved from preflight to a post-conductor
  readiness check, so on-`openemr-tag` was exactly the right unblock.

- **2026-07-22 → 2026-07-23**: Workstream 7 Phases 5 + 6 SHIPPED,
  closing the release-mechanism migration end-to-end. Phase 5.1
  ([openemr/openemr#13110](https://github.com/openemr/openemr/pull/13110))
  inverted canonical/vendored for `dispatch.schema.json` +
  `TagVerifier` + `TagVerificationResult` from openemr-devops → openemr
  and imported `VendoredFileChecker` + the reusable
  `check-vendored-contracts.yml` workflow into this repo. Phase 5.2
  ([openemr/website-openemr#210](https://github.com/openemr/website-openemr/pull/210))
  retired unused vendored TagVerifier/VerificationResult from
  website-openemr as dead code + kept `dispatch.schema.json` as an
  intentional divergent re-implementation, repointing the
  docblock/description to name openemr canonical. Phase 5.3 (relabel
  devops consumers) was skipped by design since Phase 6 wholesale-deletes
  them. Phase 5.5 verification battery ran 4/4 green
  (release-permissions-check + release-mechanism-smoketest + build-release
  dry-run producing a 385MB artifact bundle + ship-release dry-run
  diagnostic). The battery surfaced **three latent Phase-2-port bugs**
  that shipped as parallel fix PRs — the class of "we never fully
  end-to-end-ran the ported code between Phase 2 landing and today":
  openemr/openemr#13115 (`tools/release/.gitignore` + ship-release dry-run
  `permissions: contents: read`), openemr/openemr#13126 (`summary.php`
  empty-milestone acceptance + missing checklist templates
  `full-checklist.md` + `patch-checklist.md` ported from devops), and
  openemr/openemr#13132 (CLI test backfill for 7 bin scripts —
  dispatch.php, preflight.php, create-tag.php, verify-tag.php,
  ship-release.php, package-assemble.php, patch-assemble.php — plus a
  rabbit-fix pass rewriting them to a deterministic-local-error pattern).
  Also landed alongside: openemr/openemr#13100 (sync-byte-identical
  double-delete bug from Phase 3b's DocsRefreshResult→DownstreamRefreshResult
  rename), #13108 (RELEASE_PROCESS.md Phase-3c closure sweep),
  #13116 (rel-820 stale caller cleanup),
  #13113 / #13117 / #13128 (rel-820 refire sync fixes),
  #13120 (statuses:write probe on release-permissions-check).
  Phase 6 SHIPPED 2026-07-23 as
  [openemr/openemr-devops#863](https://github.com/openemr/openemr-devops/pull/863):
  wholesale delete of the devops release-mechanism surface — 98 files /
  ~13k lines removed (ship-release.yml, build-release*.yml, build-patch.yml,
  release-amendment.yml, release-announcements.yml, all of
  `tools/release/**`, `dispatch.schema.json`, `TagVerifier`,
  `TagVerificationResult`, checklist templates, announcement
  renderer/templates). Umbrella issues closed via the Phase 6 PR body:
  openemr-devops#664 (workstream 7 umbrella), #706 (gap-closure
  umbrella), #711 (announcement posting umbrella); sub-issue #761 had
  already closed during Phase 3c via website-openemr#207. Post-Phase-6
  state: `openemr/openemr` is the sole canonical home for release
  automation (conductor + build + ship-release + contracts + checklist
  templates); `openemr/website-openemr` hosts docs + announcement
  drafters; `openemr/openemr-devops` no longer carries any live
  release-mechanism code. Ship-release semi-auto / full-auto modes are
  production-ready; first real ship post-Phase-6 will use `semi-auto`
  as training wheels. Next real production event is the rel-830 branch
  cut in ~2 weeks; 8.1.x was skipped intentionally.

- **2026-07-23**: Added G30 — release-prep smoketest / release-event
  GitHub App rate-limit exposure. Two proposed follow-up fixes on
  the queue: rate-limit-aware backoff in `runGh()` (parse
  `x-ratelimit-reset` header, sleep to reset) and batched
  commit→PR resolution (`gh pr list --search "sha:A sha:B ..."`
  in place of per-commit `/commits/{sha}/pulls`). Both compose;
  neither is scoped into #13141's retry PR.

- **2026-07-23**: G30 SHIPPED as openemr/openemr#13146 (structural
  batching half — 25 SHAs per `gh pr list --search` query,
  ~200 API calls per changelog build → ~8, 96% reduction).
  Rate-limit-aware-backoff half explicitly skipped as obsoleted
  by the call-count reduction. Combined with #13141's retry
  loop (still in place), release App installation is now
  well-defended against both isolated flakes and sustained
  rate-limit exhaustion.
