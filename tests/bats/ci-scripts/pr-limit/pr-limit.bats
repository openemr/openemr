# BATS tests for .github/scripts/pr-limit.sh
#
# Runs the script against a mock `gh` (see helpers.bash + gh-mock.sh).
# Covers:
#   - an author's oldest PR_LIMIT pull requests pass, the rest fail, with
#     one comment each; drafts count like any other
#   - the limit is per author, and pages are read together
#   - members, owners, collaborators, bots, deleted authors and
#     PR_LIMIT_EXEMPT logins have no limit
#   - an author over the limit with more than PR_LIMIT_MERGES merged pull
#     requests has no limit; the record is looked up only for authors over
#     the limit, and not at all with PR_LIMIT_MERGES=0
#   - pull requests opened before PR_LIMIT_SINCE pass and don't count
#   - pull requests sharing a head commit count once and all take the
#     oldest one's verdict, including whether the head counts at all
#   - a status already right is not written again; a red status whose
#     comment is missing gets the comment, as twins on one head share it
#   - a waiting pull request turns green once the author is under the limit
#   - the comment is posted once, and only when the bot posted the marker
#   - DRY_RUN prints instead of writing
#   - list, merge record, status, comment read or comment post failures
#     warn and exit 1; a failed merge record lookup writes nothing; the
#     failure status waits until the comment is there; unreadable comments
#     are not taken as "not commented yet"
#   - malformed PR_LIMIT / PR_LIMIT_SINCE / PR_LIMIT_MERGES and missing
#     REPO -> error

bats_require_minimum_version 1.5.0

load 'helpers'

setup() {
    setup_test_dir
}

teardown() {
    teardown_test_dir
}

@test "fourth open pull request by one author -> failure and a comment" {
    MOCK_PULLS=$(pages "$(pr 1 alice NONE 2026-12-20),$(pr 2 alice NONE 2026-12-21),$(pr 3 alice NONE 2026-12-22),$(pr 4 alice NONE 2026-12-23)") \
        run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ ${lines[0]} = '#1: success (1 of 4 open by alice)' ]]
    [[ ${lines[2]} = '#3: success (3 of 4 open by alice)' ]]
    [[ ${lines[3]} = '#4: failure (4 of 4 open by alice, limit 3, commented)' ]]
    grep -qx 'sha4 failure Over the limit of 3 open pull requests per author' statuses.log
    grep -qx 'sha1 success Within the limit of 3 open pull requests per author' statuses.log
    [[ $(head -n 1 posted/4.md) = '<!-- pr-limit -->' ]]
    grep -q '@alice. Each author can have 3 open pull requests here at a time, and you have 4' posted/4.md
    [[ $(ls posted) = '4.md' ]]
}

@test "oldest pull requests pass, whatever their numbers" {
    MOCK_PULLS=$(pages "$(pr 9 alice NONE 2026-12-20),$(pr 5 alice NONE 2026-12-24)") \
        PR_LIMIT=1 run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ ${lines[0]} = '#5: failure (2 of 2 open by alice, limit 1, commented)' ]]
    [[ ${lines[1]} = '#9: success (1 of 2 open by alice)' ]]
}

@test "the limit is per author, across pages" {
    MOCK_PULLS=$(pages "$(pr 1 alice CONTRIBUTOR 2026-12-20),$(pr 2 bob NONE 2026-12-20)" \
        "$(pr 3 bob NONE 2026-12-21),$(pr 4 alice CONTRIBUTOR 2026-12-21)") \
        PR_LIMIT=1 run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ ${output} = *'#1: success (1 of 2 open by alice)'* ]]
    [[ ${output} = *'#2: success (1 of 2 open by bob)'* ]]
    [[ ${output} = *'#3: failure (2 of 2 open by bob, limit 1, commented)'* ]]
    [[ ${output} = *'#4: failure (2 of 2 open by alice, limit 1, commented)'* ]]
    [[ $(< graphql.log) = 'openemr openemr' ]]
}

@test "members, owners, collaborators, bots, deleted authors and exempt logins -> no limit" {
    local ghost
    ghost=$(pr 6 x NONE 2026-12-20 | jq -c '.author = null')
    MOCK_PULLS=$(pages "$(pr 1 m MEMBER 2026-12-20),$(pr 2 m MEMBER 2026-12-21),$(pr 3 o OWNER 2026-12-20),$(pr 4 c COLLABORATOR 2026-12-20),$(pr 5 'dependabot' NONE 2026-12-20 '' Bot),${ghost},$(pr 7 Trusted CONTRIBUTOR 2026-12-20),$(pr 8 Trusted CONTRIBUTOR 2026-12-21)") \
        PR_LIMIT=1 PR_LIMIT_EXEMPT=' someone  trusted ' run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ ${lines[0]} = '#1: success (exempt, m)' ]]
    [[ ${lines[5]} = '#6: success (exempt, ghost)' ]]
    [[ ${lines[7]} = '#8: success (exempt, Trusted)' ]]
    [[ $(grep -c ' success No limit for this author$' statuses.log) -eq 8 ]]
    [[ ! -e posted ]]
}

@test "opened before PR_LIMIT_SINCE -> success, and doesn't count" {
    MOCK_PULLS=$(pages "$(pr 1 alice NONE 2026-12-01),$(pr 2 alice NONE 2026-12-02),$(pr 3 alice NONE 2026-12-18),$(pr 4 alice NONE 2026-12-19)") \
        PR_LIMIT=1 PR_LIMIT_SINCE=2026-12-18 run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ ${lines[0]} = '#1: success (opened before the limit, alice)' ]]
    [[ ${lines[2]} = '#3: success (1 of 2 open by alice)' ]]
    [[ ${lines[3]} = '#4: failure (2 of 2 open by alice, limit 1, commented)' ]]
    grep -qx 'sha2 success Opened before the limit started' statuses.log
}

@test "PR_LIMIT_SINCE with a time compares to the second" {
    MOCK_PULLS=$(pages "$(pr 1 alice NONE 2026-12-18),$(pr 2 alice NONE 2026-12-19)") \
        PR_LIMIT=1 PR_LIMIT_SINCE=2026-12-18T12:00:01Z run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ ${lines[0]} = '#1: success (opened before the limit, alice)' ]]
    [[ ${lines[1]} = '#2: success (1 of 1 open by alice)' ]]
}

@test "same head on two pull requests -> counts once, same verdict" {
    local twin
    twin=$(pr 5 alice NONE 2026-12-25 | jq -c '.headRefOid = "sha4"')
    MOCK_PULLS=$(pages "$(pr 1 alice NONE 2026-12-20),$(pr 2 alice NONE 2026-12-21),$(pr 4 alice NONE 2026-12-24),${twin}") \
        PR_LIMIT=2 run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ ${output} = *'#4: failure (3 of 3 open by alice, limit 2, commented)'* ]]
    [[ ${output} = *'#5: failure (3 of 3 open by alice, limit 2, commented)'* ]]
    [[ $(grep -c '^sha4 failure' statuses.log) -ge 1 ]]
    ! grep -q '^sha4 success' statuses.log
}

@test "same head within the limit -> both pass" {
    local twin
    twin=$(pr 2 alice NONE 2026-12-21 | jq -c '.headRefOid = "sha1"')
    MOCK_PULLS=$(pages "$(pr 1 alice NONE 2026-12-20),${twin}") PR_LIMIT=1 run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ ${output} = *'#1: success (1 of 1 open by alice)'* ]]
    [[ ${output} = *'#2: success (1 of 1 open by alice)'* ]]
    ! grep -q failure statuses.log
}

@test "shared head across authors -> the oldest pull request's verdict" {
    local later
    later=$(pr 3 alice NONE 2026-12-22 | jq -c '.headRefOid = "sha9"')
    MOCK_PULLS=$(pages "$(pr 9 m MEMBER 2026-12-19),$(pr 1 alice NONE 2026-12-20),${later}") \
        PR_LIMIT=1 run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ ${output} = *'#3: success (exempt, alice)'* ]]
    [[ ${output} = *'#9: success (exempt, m)'* ]]
    ! grep -q failure statuses.log
}

@test "status already right -> nothing written" {
    MOCK_PULLS=$(pages "$(pr 1 alice NONE 2026-12-20 SUCCESS),$(pr 2 alice NONE 2026-12-21 FAILURE),$(pr 3 m MEMBER 2026-12-20 SUCCESS)") \
        MOCK_COMMENTS="[[$(comment 'github-actions[bot]' '<!-- pr-limit -->')]]" \
        PR_LIMIT=1 run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ -z ${output} ]]
    [[ ! -e statuses.log ]]
    [[ ! -e posted ]]
}

@test "red status without its comment -> comment retried, status left alone" {
    MOCK_PULLS=$(pages "$(pr 1 alice NONE 2026-12-20 SUCCESS),$(pr 2 alice NONE 2026-12-21 FAILURE)") \
        PR_LIMIT=1 run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ ${output} = '#2: failure (2 of 2 open by alice, limit 1, commented)' ]]
    [[ -e posted/2.md ]]
    [[ ! -e statuses.log ]]
    MOCK_PULLS=$(pages "$(pr 1 alice NONE 2026-12-20 SUCCESS),$(pr 2 alice NONE 2026-12-21 FAILURE)") \
        PR_LIMIT=1 DRY_RUN=true run bash "${PR_LIMIT_SCRIPT}"
    [[ -z ${output} ]]
}

@test "pre-cutoff head with a newer twin -> the head doesn't count" {
    local twin
    twin=$(pr 5 alice NONE 2026-12-25 | jq -c '.headRefOid = "sha1"')
    MOCK_PULLS=$(pages "$(pr 1 alice NONE 2026-12-01),${twin},$(pr 6 alice NONE 2026-12-26),$(pr 7 alice NONE 2026-12-27),$(pr 8 alice NONE 2026-12-28)") \
        PR_LIMIT=3 PR_LIMIT_SINCE=2026-12-18 run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ ${output} = *'#1: success (opened before the limit, alice)'* ]]
    [[ ${output} = *'#5: success (opened before the limit, alice)'* ]]
    [[ ${output} = *'#8: success (3 of 3 open by alice)'* ]]
    ! grep -q failure statuses.log
}

@test "back under the limit -> the waiting pull request turns green" {
    MOCK_PULLS=$(pages "$(pr 2 alice NONE 2026-12-21 FAILURE)") \
        PR_LIMIT=1 run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ ${output} = '#2: success (1 of 1 open by alice)' ]]
    grep -qx 'sha2 success Within the limit of 1 open pull requests per author' statuses.log
}

@test "new push over the limit -> status set again, no second comment" {
    MOCK_PULLS=$(pages "$(pr 1 alice NONE 2026-12-20 SUCCESS),$(pr 2 alice NONE 2026-12-21)") \
        MOCK_COMMENTS="[[$(comment someone hi)],[$(comment 'github-actions[bot]' '<!-- pr-limit -->')]]" \
        PR_LIMIT=1 run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ ${output} = '#2: failure (2 of 2 open by alice, limit 1)' ]]
    grep -qx 'sha2 failure Over the limit of 1 open pull requests per author' statuses.log
    [[ ! -e posted ]]
}

@test "marker posted by someone else -> still commented" {
    MOCK_PULLS=$(pages "$(pr 1 alice NONE 2026-12-20),$(pr 2 alice NONE 2026-12-21)") \
        MOCK_COMMENTS="[[$(comment alice '<!-- pr-limit -->')]]" \
        PR_LIMIT=1 run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ -e posted/2.md ]]
}

@test "DRY_RUN prints instead of writing" {
    MOCK_PULLS=$(pages "$(pr 1 alice NONE 2026-12-20),$(pr 2 alice NONE 2026-12-21)") \
        PR_LIMIT=1 DRY_RUN=true run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ ${lines[0]} = '#1: would set success (1 of 2 open by alice)' ]]
    [[ ${lines[1]} = '#2: would set failure (2 of 2 open by alice, limit 1)' ]]
    [[ ! -e statuses.log ]]
    [[ ! -e posted ]]
}

@test "no open pull requests -> says so" {
    run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ ${output} = 'No open pull requests.' ]]
}

@test "list fails -> warning, exit 1" {
    MOCK_GRAPHQL_EXIT=1 run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ ${output} = *'Could not list the open pull requests.'* ]]
}

@test "status write fails -> warns, keeps going, exit 1" {
    MOCK_PULLS=$(pages "$(pr 1 alice NONE 2026-12-20),$(pr 2 bob NONE 2026-12-20)") \
        MOCK_STATUS_EXIT=1 GITHUB_ACTIONS=true run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ ${output} = *'::warning::Could not set the status on #1.'* ]]
    [[ ${output} = *'::warning::Could not set the status on #2.'* ]]
}

@test "comment read or post fails -> failure status not written, exit 1" {
    local pulls
    pulls=$(pages "$(pr 1 alice NONE 2026-12-20),$(pr 2 alice NONE 2026-12-21)")
    MOCK_PULLS=${pulls} MOCK_COMMENTS_EXIT=1 PR_LIMIT=1 run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ ${output} = *'Could not read the comments on #2.'* ]]
    [[ ! -e posted ]]
    ! grep -q '^sha2 ' statuses.log
    grep -q '^sha1 success' statuses.log
    MOCK_PULLS=${pulls} MOCK_POST_EXIT=1 PR_LIMIT=1 run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ ${output} = *'Could not comment on #2.'* ]]
    [[ ${output} != *'#2: failure'* ]]
    ! grep -q '^sha2 ' statuses.log
}

@test "comment already there -> failure status written, no new comment" {
    MOCK_PULLS=$(pages "$(pr 1 alice NONE 2026-12-20 SUCCESS),$(pr 2 alice NONE 2026-12-21 SUCCESS)") \
        MOCK_COMMENTS="[[$(comment 'github-actions[bot]' '<!-- pr-limit -->')]]" \
        PR_LIMIT=1 run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ ${output} = '#2: failure (2 of 2 open by alice, limit 1)' ]]
    [[ ! -e posted ]]
}

@test "over the limit with more than PR_LIMIT_MERGES merged -> no limit" {
    MOCK_PULLS=$(pages "$(pr 1 regular CONTRIBUTOR 2026-12-20),$(pr 2 regular CONTRIBUTOR 2026-12-21),$(pr 3 newbie NONE 2026-12-20),$(pr 4 newbie NONE 2026-12-21),$(pr 5 single NONE 2026-12-20)") \
        MOCK_MERGED='{"regular": 6, "newbie": 5, "single": 40}' PR_LIMIT=1 run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ ${lines[0]} = 'regular: no limit, 6 pull requests merged since '* ]]
    [[ ${output} = *'#1: success (exempt, regular)'* ]]
    [[ ${output} = *'#2: success (exempt, regular)'* ]]
    [[ ${output} = *'#4: failure (2 of 2 open by newbie, limit 1, commented)'* ]]
    [[ ${output} = *'#5: success (1 of 1 open by single)'* ]]
    # Only authors over the limit are looked up, over the last 365 days.
    [[ $(wc -l < search.log) -eq 2 ]]
    grep -Eq '^repo:openemr/openemr is:pr is:merged author:newbie merged:>=[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$' search.log
    ! grep -q 'author:single' search.log
}

@test "PR_LIMIT_MERGES sets the threshold, 0 turns the lookup off" {
    local pulls
    pulls=$(pages "$(pr 1 alice NONE 2026-12-20),$(pr 2 alice NONE 2026-12-21)")
    MOCK_PULLS=${pulls} MOCK_MERGED='{"alice": 2}' PR_LIMIT=1 PR_LIMIT_MERGES=1 run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ ${output} = *'#2: success (exempt, alice)'* ]]
    rm -f statuses.log search.log
    MOCK_PULLS=${pulls} MOCK_MERGED='{"alice": 99}' PR_LIMIT=1 PR_LIMIT_MERGES=0 run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ ${output} = *'#2: failure (2 of 2 open by alice, limit 1, commented)'* ]]
    [[ ! -e search.log ]]
}

@test "merge record lookup fails -> nothing written, exit 1" {
    MOCK_PULLS=$(pages "$(pr 1 alice NONE 2026-12-20),$(pr 2 alice NONE 2026-12-21)") \
        MOCK_SEARCH_EXIT=1 PR_LIMIT=1 run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ ${output} = *'Could not read the merge record of alice.'* ]]
    [[ ! -e statuses.log ]]
    [[ ! -e posted ]]
}

@test "comments that aren't JSON -> no comment, exit 1" {
    MOCK_PULLS=$(pages "$(pr 1 alice NONE 2026-12-20),$(pr 2 alice NONE 2026-12-21)") \
        MOCK_COMMENTS='not json' PR_LIMIT=1 run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ ${output} = *'Could not read the comments on #2.'* ]]
    [[ ! -e posted ]]
}

@test "malformed PR_LIMIT, PR_LIMIT_SINCE or PR_LIMIT_MERGES -> error before any call" {
    PR_LIMIT=0 run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ ${output} = *'PR_LIMIT must be a positive number, not 0.'* ]]
    PR_LIMIT_SINCE=12/18/2026 run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ ${output} = *'PR_LIMIT_SINCE must look like 2026-12-18'* ]]
    PR_LIMIT_MERGES=five run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ ${output} = *'PR_LIMIT_MERGES must be a number, not five.'* ]]
    PR_LIMIT_MERGES=08 run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ ${output} = *'PR_LIMIT_MERGES must be a number, not 08.'* ]]
    [[ ! -e graphql.log ]]
}

@test "missing REPO -> error" {
    unset REPO
    run bash "${PR_LIMIT_SCRIPT}"
    [[ ${status} -ne 0 ]]
    [[ ${output} = *'REPO must be set'* ]]
}
