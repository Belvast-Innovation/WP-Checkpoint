#!/usr/bin/env bash
#
# The integration runs a change is judged by on the development machine, one after another, from the repository
# wp-env mounts: both full suites, then the tests that start real WP-CLI processes (the group wp-cli) under each
# pinned WP-CLI.
#
#   bin/full-run.sh [--without-old-wp-cli] [<step> ...]
#
# Steps (all four, in this order, when none is named):
#
#   single       the suite on a single site
#   ms           the suite on a multisite
#   cli-2.12.0   the group wp-cli under the pinned WP-CLI 2.12.0
#   cli-3.0.1    the group wp-cli under the pinned WP-CLI 3.0.1
#
# Every step hands the tests the pinned WP-CLI 2.7.1 as the one older than the plugin's commands accept
# (WPCHECKPOINT_TEST_OLD_WP_CLI) and says that the test of their refusal must run (WPCHECKPOINT_TEST_NEEDS_OLD_WP_CLI=1:
# skipped, it fails), as the PHP 7.4 jobs of CI do. --without-old-wp-cli leaves both out; the first line the script
# says, and the first line of its status file, then say so: such a run did not see the refusal.
#
# No run writes over another's results. Every file of a run is named after the commit checked out and the moment the
# script started, "<short SHA>-<YYYYMMDD>T<HHMMSS>Z" (UTC), in the test output directory (../wp-checkpoint-test-output
# beside the repository, or WPCHECKPOINT_TEST_OUTPUT; it must be the directory .wp-env.json maps into the containers,
# where the junit files are written):
#
#   full-run-<stamp>.txt        what was asked, "<step> status=<exit status>" as each step ends, then the summary
#   <step>-<stamp>.txt          the step's output
#   junit-<step>-<stamp>.xml    each test's result (bin/test-integration.sh, handed the stamp, puts it in the name)
#
# A name that is there already stops the script before anything runs.
#
# A working tree that is not the commit (git status --porcelain says anything: a tracked file changed, a file not
# tracked) is run all the same, with "-dirty" after the SHA in every name, and said in capitals at the start and
# again at the end, on the output and in the status file: what ran is not that commit, and the run is not evidence of
# what the commit does.
#
# A step that fails does not stop the ones after it. The summary at the end, on the output and in the status file,
# says each step's result by name, then one line for the run: passed only when every step ended with 0.
#
# The port variables of wp-env (WP_ENV_PORT, WP_ENV_TESTS_PORT) are the caller's. Exit status: 0 when every step
# ended with 0, else 1; 2 for a step that is not one of the four or an option that is not known.
# (WPCHECKPOINT_FULL_RUN_TIME names the moment, for this script's own test.)

set -uo pipefail

for name in $(env | sed -n 's/^\(GIT_[A-Za-z0-9_]*\)=.*/\1/p'); do
	unset "$name"
done

REPO=$(CDPATH='' cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
OUT="${WPCHECKPOINT_TEST_OUTPUT:-$REPO/../wp-checkpoint-test-output}"
OLD_VERSION=2.7.1
OLD="WPCHECKPOINT_TEST_OLD_WP_CLI=$OLD_VERSION WPCHECKPOINT_TEST_NEEDS_OLD_WP_CLI=1 "
STEPS=()

for arg in "$@"; do
	case "$arg" in
		--without-old-wp-cli) OLD="" ;;
		single | ms | cli-2.12.0 | cli-3.0.1) STEPS+=("$arg") ;;
		*)
			echo "Not a step or an option of bin/full-run.sh: $arg (steps: single, ms, cli-2.12.0, cli-3.0.1; option: --without-old-wp-cli)." >&2
			exit 2
			;;
	esac
done
[ "${#STEPS[@]}" -gt 0 ] || STEPS=(single ms cli-2.12.0 cli-3.0.1)

cd "$REPO" || exit 1
SHA=$(git rev-parse --short HEAD) || exit 1
case "$SHA" in
	"" | *[!0-9a-f]*) echo "The commit checked out could not be read ($SHA)." >&2; exit 1 ;;
esac
DIRTY=""
CHANGED=$(git status --porcelain) || exit 1
if [ -n "$CHANGED" ]; then
	SHA="$SHA-dirty"
	DIRTY="THE WORKING TREE IS NOT THE COMMIT ${SHA%-dirty} (-dirty in every name): what ran is not that commit, and this run is NOT evidence of what the commit does."
fi
TIME=${WPCHECKPOINT_FULL_RUN_TIME:-$(date -u '+%Y%m%dT%H%M%SZ')}
if ! [[ "$TIME" =~ ^[0-9]{8}T[0-9]{6}Z$ ]]; then
	echo "The moment of the run is not one (YYYYMMDDTHHMMSSZ): $TIME." >&2
	exit 1
fi
STAMP="$SHA-$TIME"
mkdir -p "$OUT" || exit 1
STATUS="$OUT/full-run-$STAMP.txt"
NAMES=("$STATUS")
for step in "${STEPS[@]}"; do
	NAMES+=("$OUT/$step-$STAMP.txt" "$OUT/junit-$step-$STAMP.xml")
done
for name in "${NAMES[@]}"; do
	if [ -e "$name" ]; then
		echo "$name is there already; nothing is written over, and nothing ran." >&2
		exit 1
	fi
done

if [ -n "$OLD" ]; then
	SAID="Older WP-CLI handed to every step: $OLD_VERSION, and the test of the refusal must run (WPCHECKPOINT_TEST_NEEDS_OLD_WP_CLI=1)."
else
	SAID="NO older WP-CLI is handed to the steps (--without-old-wp-cli): the test of the plugin's refusal under one may be skipped, and this run did not see it."
fi
echo "$SAID"
printf '%s\nhead %s; steps: %s\n' "$SAID" "$SHA" "${STEPS[*]}" > "$STATUS" || exit 1
[ -z "$DIRTY" ] || echo "$DIRTY" | tee -a "$STATUS"
echo "Results: $STATUS"

# The phars the steps name, fetched once on the host (checked again in the container before they are used).
PINNED=()
[ -n "$OLD" ] && PINNED+=("$OLD_VERSION")
for step in "${STEPS[@]}"; do
	case "$step" in cli-*) PINNED+=("${step#cli-}") ;; esac
done
for version in ${PINNED[@]+"${PINNED[@]}"}; do
	sh "$REPO/bin/wp-cli-pinned.sh" "$version" "$OUT" > /dev/null || exit 1
done

FAILED=()
SUMMARY=()
for step in "${STEPS[@]}"; do
	case "$step" in
		single) BEFORE=""; ARGS="" ;;
		ms) BEFORE="WP_TESTS_MULTISITE=1 "; ARGS="" ;;
		cli-*) BEFORE="WPCHECKPOINT_TEST_WP_CLI=${step#cli-} "; ARGS="--group wp-cli " ;;
	esac
	"$REPO/bin/wp-env-run.sh" tests-cli --env-cwd=wp-content/plugins/wp-checkpoint sh -c "${BEFORE}${OLD}WPCHECKPOINT_TEST_LOOPBACK_HOST=http://tests-wordpress WPCHECKPOINT_TEST_STAMP=$STAMP sh bin/test-integration.sh ${ARGS}--log-junit junit-$step.xml" > "$OUT/$step-$STAMP.txt" 2>&1
	rc=$?
	echo "$step status=$rc" | tee -a "$STATUS"
	if [ "$rc" -eq 0 ]; then
		SUMMARY+=("  $step: passed")
	else
		SUMMARY+=("  $step: FAILED (status $rc; $step-$STAMP.txt)")
		FAILED+=("$step")
	fi
done
{
	echo "Summary of the run $STAMP:"
	printf '%s\n' "${SUMMARY[@]}"
	if [ "${#FAILED[@]}" -eq 0 ]; then
		echo "Every step passed (${#STEPS[@]} of ${#STEPS[@]})."
	else
		echo "THE RUN FAILED: ${#FAILED[@]} of ${#STEPS[@]} steps failed (${FAILED[*]})."
	fi
	[ -z "$DIRTY" ] || echo "$DIRTY"
} | tee -a "$STATUS"
[ "${#FAILED[@]}" -eq 0 ] || exit 1
exit 0
