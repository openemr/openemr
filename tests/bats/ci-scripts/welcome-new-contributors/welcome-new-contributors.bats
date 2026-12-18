# BATS tests for .github/scripts/welcome-new-contributors.sh
#
# Runs the script against a mock `gh` (see helpers.bash + gh-mock.sh).
# Covers:
#   - a first issue and a first pull request get their own messages
#   - bots, members and contributors are skipped
#   - an author with an earlier item of the same kind is skipped
#   - an item that already has the welcome is skipped, but only when the
#     bot posted the marker
#   - an incomplete search fails the item
#   - a non-numeric argument fails the item
#   - the sweep picks recent pull requests by new authors only
#   - DRY_RUN prints instead of posting
#   - read, search or post failures warn, keep going, and exit 1
#   - missing required env -> error

bats_require_minimum_version 1.5.0

load 'helpers'

setup() {
    setup_test_dir
}

teardown() {
    teardown_test_dir
}

@test "first issue -> welcomed with the issue message" {
    item 7 issue newbie NONE
    run bash "${WELCOME_SCRIPT}" 7
    [[ ${status} -eq 0 ]]
    [[ ${output} = '#7: welcomed newbie' ]]
    [[ $(head -n 1 posted/7.md) = '<!-- welcome-new-contributors -->' ]]
    grep -q '@newbie, and thank you for your first issue' posted/7.md
    ! grep -q '{author}' posted/7.md
}

@test "first pull request -> welcomed with the pull request message" {
    item 8 pr newbie FIRST_TIME_CONTRIBUTOR
    run bash "${WELCOME_SCRIPT}" 8
    [[ ${status} -eq 0 ]]
    grep -q '@newbie, and thank you for your first pull request' posted/8.md
}

@test "search asks for earlier items of the same kind by the same author" {
    item 8 pr newbie FIRST_TIMER
    run bash "${WELCOME_SCRIPT}" 8
    [[ ${status} -eq 0 ]]
    [[ $(< search.log) = 'repo:openemr/openemr is:pr author:newbie created:<2026-12-15T10:00:00Z' ]]
}

@test "bot -> skipped" {
    item 9 pr 'dependabot[bot]' NONE Bot
    run bash "${WELCOME_SCRIPT}" 9
    [[ ${status} -eq 0 ]]
    [[ ${output} = *'is a bot'* ]]
    [[ ! -e posted/9.md ]]
}

@test "member or contributor -> skipped without a search" {
    item 10 issue maintainer MEMBER
    item 11 pr regular CONTRIBUTOR
    run bash "${WELCOME_SCRIPT}" 10 11
    [[ ${status} -eq 0 ]]
    [[ ! -e search.log ]]
    [[ ! -e posted ]]
}

@test "earlier item of the same kind -> skipped" {
    item 12 issue returning NONE
    MOCK_PRIOR=2 run bash "${WELCOME_SCRIPT}" 12
    [[ ${status} -eq 0 ]]
    [[ ${output} = '#12: skipped, returning opened 2 earlier issue(s)' ]]
    [[ ! -e posted ]]
}

@test "already welcomed by the bot -> skipped" {
    item 13 issue newbie NONE
    MOCK_COMMENTS="[[$(comment someone hi)],[$(comment 'github-actions[bot]' '<!-- welcome-new-contributors -->')]]" \
        run bash "${WELCOME_SCRIPT}" 13
    [[ ${status} -eq 0 ]]
    [[ ${output} = '#13: skipped, already welcomed' ]]
    [[ ! -e posted ]]
}

@test "marker in someone else's comment -> still welcomed" {
    item 13 issue newbie NONE
    MOCK_COMMENTS="[[$(comment someone '<!-- welcome-new-contributors -->')]]" \
        run bash "${WELCOME_SCRIPT}" 13
    [[ ${status} -eq 0 ]]
    [[ -e posted/13.md ]]
}

@test "WELCOME_BOT_LOGIN names the posting account" {
    item 13 issue newbie NONE
    MOCK_COMMENTS="[[$(comment welcome-app '<!-- welcome-new-contributors -->')]]" \
        WELCOME_BOT_LOGIN=welcome-app run bash "${WELCOME_SCRIPT}" 13
    [[ ${status} -eq 0 ]]
    [[ ${output} = '#13: skipped, already welcomed' ]]
}

@test "incomplete search -> warns, exit 1, no welcome" {
    item 7 issue newbie NONE
    MOCK_INCOMPLETE=true run bash "${WELCOME_SCRIPT}" 7
    [[ ${status} -eq 1 ]]
    [[ ${output} = *'warning: The search for earlier items of newbie was incomplete.'* ]]
    [[ ! -e posted ]]
}

@test "non-numeric argument -> warns, keeps going, exit 1" {
    item 8 pr newbie NONE
    run bash "${WELCOME_SCRIPT}" '8;rm' 8
    [[ ${status} -eq 1 ]]
    [[ ${output} = *'warning: Not an issue or pull request number: 8;rm'* ]]
    [[ -e posted/8.md ]]
}

@test "sweep -> only recent pull requests by new authors, across pages" {
    item 20 pr newbie FIRST_TIME_CONTRIBUTOR
    item 22 pr later FIRST_TIMER
    MOCK_PULLS="[[$(pull 20 FIRST_TIME_CONTRIBUTOR 1),$(pull 21 MEMBER 1)],[$(pull 22 FIRST_TIMER 2),$(pull 23 NONE 5)]]" \
        run bash "${WELCOME_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ -e posted/20.md ]]
    [[ -e posted/22.md ]]
    [[ $(find posted -type f | wc -l) -eq 2 ]]
}

@test "sweep honors LOOKBACK_HOURS" {
    item 23 pr newbie NONE
    MOCK_PULLS="[[$(pull 23 NONE 5)]]" LOOKBACK_HOURS=6 run bash "${WELCOME_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ -e posted/23.md ]]
}

@test "sweep with nothing recent -> no output, exit 0" {
    run bash "${WELCOME_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ -z ${output} ]]
}

@test "DRY_RUN -> prints the welcome without posting" {
    item 7 issue newbie NONE
    DRY_RUN=true run bash "${WELCOME_SCRIPT}" 7
    [[ ${status} -eq 0 ]]
    [[ ${output} = '#7: would welcome newbie with:'* ]]
    [[ ! -e posted ]]
}

@test "unreadable item -> warns, keeps going, exit 1" {
    item 8 pr newbie NONE
    run bash "${WELCOME_SCRIPT}" 404 8
    [[ ${status} -eq 1 ]]
    [[ ${output} = *'warning: Could not read #404.'* ]]
    [[ -e posted/8.md ]]
}

@test "search failure -> warns, exit 1" {
    item 7 issue newbie NONE
    MOCK_SEARCH_EXIT=1 run bash "${WELCOME_SCRIPT}" 7
    [[ ${status} -eq 1 ]]
    [[ ${output} = *'warning: Could not search the earlier items of newbie.'* ]]
}

@test "post failure -> ::warning:: annotation on Actions, exit 1" {
    item 7 issue newbie NONE
    GITHUB_ACTIONS=true MOCK_POST_EXIT=1 run bash "${WELCOME_SCRIPT}" 7
    [[ ${status} -eq 1 ]]
    [[ ${output} = *'::warning::Could not comment on #7.'* ]]
}

@test "missing REPO -> error" {
    unset REPO
    run bash "${WELCOME_SCRIPT}" 7
    [[ ${status} -ne 0 ]]
    [[ ${output} = *'REPO must be set'* ]]
}
