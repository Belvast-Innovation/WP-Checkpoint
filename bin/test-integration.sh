#!/bin/sh
# The integration suite, run from a directory of its own: never from the plugin's directory, which wp-env mounts
# from the developer's repository (read and write). A path that resolves against the working directory by mistake
# (an empty or relative one) then lands in a directory made for this run, not in the repository.
#
#   sh bin/test-integration.sh [phpunit arguments]
#
# The run gets a directory of its own, "{TMPDIR}/wpcheckpoint-it.XXXXXX": "cwd" is its working directory and "tmp"
# its temporary directory (TMPDIR), so two runs in one container never see each other's temporary entries (the
# leftover check, tests/Fixtures/Leftovers.php, looks at this one only).
#
# Arguments go to PHPUnit. The paths in them are taken relative to the plugin's directory, as before: a test file or
# directory, and the values of the options that name one (--log-*, --testdox-html, --testdox-text, --testdox-xml,
# --coverage-*, --cache-result-file, --bootstrap, --prepend, --list-tests-xml, --dump-xdebug-filter, --whitelist).
# --include-path, a list, is passed as given: name its directories in full. The configuration is phpunit.xml when
# there is one, else phpunit.xml.dist; a -c of your own is not supported.
#
# Anything the suite leaves in its working directory is kept there and fails the run: a test wrote to a relative
# path. Used by npm run test:integration and CI, through bin/wp-env-run.sh (started without it, `composer
# test:integration` in a container for one, the run is not given the test library's version and does not start). A run during which files under src/ or
# tests/ changed is declared not valid and exits with status 70, whatever the suite said.
#
# Generated tests cover as many cases as the environment variables in COVERAGE say (NAME=default). A run with any of
# them set to another value, smaller or larger, ends with a summary line calling it a PARTIAL run: it is not evidence
# that the code is ready, which takes a run at the defaults on the head commit (a larger count is extra coverage only).
# The exit status does not change.
#
# Before PHPUnit, with the lock held, tests/Fixtures/maintenance-precheck.php says the restore's maintenance files in
# the test site's WordPress directory (a run stopped while a test held one leaves it; a held .maintenance stops the
# suite's own start at WordPress's maintenance page), and removes this plugin's, on wp-env's test site only
# (WPCHECKPOINT_TEST_MAINTENANCE_REMOVE=0 lists only). With .maintenance still there the run does not start (status 76;
# any other failure of the check, status 1); with a file of a run without WordPress there (the runtime, the visitor
# file, the runtime log) it does not start either and nothing is removed (status 77). Then tests/Fixtures/leftovers-precheck.php lists the entries of the
# test site's uploads directory under a name the tests make there (read from the tests) and a restore's loader probe
# in its must-use plugins directory: an earlier run left them, and the run does not start (status 77) until they are
# removed. Then tests/Fixtures/jobs-table-precheck.php asks the tests database for the jobs table: a run stopped in the
# middle of a test that had dropped it leaves the database without it, and the tests that read it from another process
# fail for a reason not their own; without the table, or without a column of the schema's version, the run does not
# start (status 77) and the message says how to make it again. Then tests/Fixtures/plugin-entries.php counts the entries of this plugin's
# directory, as the restore counts its own copy, and warns when they come near the restore's limit: the suite's
# restores read a stand-in (tests/Fixtures/Restore/PluginStandIn.php), but the test of the count on the real directory
# fails past it.
#
# One run at a time: runs share the tests database, and a second one's start (the core test library reinstalls the
# tables; the leftover check removes an earlier run's) breaks the first. The lock is a flock() on
# /tmp/wpcheckpoint-integration.lock in the container every run executes in, taken on a descriptor PHPUnit inherits:
# the kernel holds it while the run's shell or its PHPUnit is alive, and lets it go when both are gone, however they
# ended. The file names the run that has it (process ID, start time and run ID) and is emptied when the run ends: a
# name left in it is a run that ended without that (killed), and is said so when the next run takes the lock; that
# run's probe directory (tests/Fixtures/ProbeDir.php) is removed as the next one starts, and the tables it left are
# listed and dropped as the suite starts (tests/Fixtures/Leftovers.php: every table neither WordPress's nor the
# plugin's, fixture tables such as swt_* among them) (WPCHECKPOINT_TEST_STALE_RUN_ID;
# the maintenance files and the storage directories an earlier run left in the test site's files are named there as
# well, then removed on wp-env's tests database: WPCHECKPOINT_TEST_MAINTENANCE_REMOVE=0 and
# WPCHECKPOINT_TEST_REMOVE_STORAGE=0 list them only;
# this run's own ID is WPCHECKPOINT_TEST_RUN_ID). Refused, the script exits with status 75. On any exit, a signal included, the lock is released and the run's directory cleaned up.
# (WPCHECKPOINT_TEST_PHPUNIT and WPCHECKPOINT_TEST_LOCK name another PHPUnit and another lock, for this script's own
# test.)
#
# The run says the WP-CLI its tests start (wp --version and where it is), before anything else it says of the test
# site. WPCHECKPOINT_TEST_WP_CLI=<version> runs them with the pinned phar of that version in place of the container's
# own wp (bin/wp-cli-pinned.sh <version>, on the host, fetches it once). It then says the WP-CLI older than 2.12 that
# one test starts to see the plugin's commands refuse (WPCHECKPOINT_TEST_OLD_WP_CLI=<version> names a pinned one; else
# the container's own wp, when it is that old).
#
# Then it says the WordPress test library's version and WordPress's, and does not start unless they are the same
# (status 78; the reason is at the check below).
#
# Its outputs (--log-junit and the other report options) named by a relative path go to the test output directory, not
# to the plugin's (whose entries a restore copies, and counts): WPCHECKPOINT_TEST_OUTPUT_DIR, by default the WordPress
# directory's wpcheckpoint-test-output, which .wp-env.json maps to ../wp-checkpoint-test-output beside the plugin's
# repository. A relative output path with no such directory stops the run (status 1). Inputs (--bootstrap, test paths)
# are still named as from the plugin's directory.
#
# No run writes over another's results: a relative output gets the run's stamp in its name, before the extension
# ("junit.xml" is written as "junit-<stamp>.xml"), and a name that is there already stops the run (status 1). The
# stamp is "<commit>-<YYYYMMDD>T<HHMMSS>Z" (UTC, the moment the script started), said at the run's start. The commit
# is the first seven characters of the one checked out, read from the plugin's .git as files (no git in the
# container is asked); "nocommit" when that cannot be read (a linked worktree, no .git). Whether the files differ
# from that commit cannot be told here: bin/full-run.sh, on the host, can, and hands its own stamp
# (WPCHECKPOINT_TEST_STAMP, "-dirty" after the commit when they do), as bin/mutate.php does. An output named by an
# absolute path is written where it says, as it is named.
# git's own environment is not the tests': started from a hook, they would inherit GIT_DIR, and a git command of a
# test would act on the hook's repository, whatever directory it ran in (tests/Fixtures/SandboxGit.php).
for name in $(env | sed -n 's/^\(GIT_[A-Za-z0-9_]*\)=.*/\1/p'); do
	unset "$name"
done
PLUGIN=$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)
OUTPUT=${WPCHECKPOINT_TEST_OUTPUT_DIR:-$PLUGIN/../../../wpcheckpoint-test-output}
PHPUNIT=${WPCHECKPOINT_TEST_PHPUNIT:-$PLUGIN/vendor/bin/phpunit}
CONFIG=$PLUGIN/phpunit.xml
[ -f "$CONFIG" ] || CONFIG=$PLUGIN/phpunit.xml.dist
LOCK=${WPCHECKPOINT_TEST_LOCK:-/tmp/wpcheckpoint-integration.lock}
HELD=""
NAMED=""
WORK=""
READY=""
BEFORE=""
PARTIAL=""
PRERELEASE=""
RAN=""
# The run's stamp: the caller's, or the commit checked out (read as files) and this moment.
STAMP=${WPCHECKPOINT_TEST_STAMP:-}
if [ -z "$STAMP" ]; then
	COMMIT=$(sed -n 1p "$PLUGIN/.git/HEAD" 2>/dev/null)
	case "$COMMIT" in
		"ref: "*)
			REF=${COMMIT#ref: }
			COMMIT=""
			case "$REF" in
				*[!A-Za-z0-9/._-]* | *..*) ;;
				refs/?*)
					COMMIT=$(sed -n 1p "$PLUGIN/.git/$REF" 2>/dev/null)
					[ -n "$COMMIT" ] || COMMIT=$(sed -n "s|^\([0-9a-f]*\) $REF\$|\1|p" "$PLUGIN/.git/packed-refs" 2>/dev/null | sed -n 1p)
					;;
			esac
			;;
	esac
	if printf '%s\n' "$COMMIT" | grep -Eq '^[0-9a-f]{40}([0-9a-f]{24})?$'; then
		COMMIT=$(printf '%s' "$COMMIT" | cut -c1-7)
	else
		COMMIT=nocommit
	fi
	STAMP="$COMMIT-$(date -u '+%Y%m%dT%H%M%SZ')"
fi
if ! printf '%s\n' "$STAMP" | grep -Eq '^([0-9a-f]{4,64}|nocommit)(-dirty)?-[0-9]{8}T[0-9]{6}Z$' || [ "$(printf '%s\n' "$STAMP" | grep -c '')" -ne 1 ]; then
	echo "The stamp given for this run's result files is not one (<commit>[-dirty]-<YYYYMMDD>T<HHMMSS>Z); the run does not start." >&2
	exit 1
fi
COVERAGE="WPCHECKPOINT_CLONE_SEQUENCES=300 WPCHECKPOINT_CLONE_SEQUENCES_SEED=1 WPCHECKPOINT_IDENTITY_SEQUENCES=200 WPCHECKPOINT_SWAP_SEQUENCES=45 WPCHECKPOINT_SWAP_SEQUENCES_SEED=1 WPCHECKPOINT_UNINSTALL_SEQUENCES=120 WPCHECKPOINT_UNINSTALL_SEQUENCES_SEED=1"

# The code the run tests: a fingerprint of every file under src/ and tests/, by content and name. PHP loads a class
# when it is first used, so a file changed during a run mixes two versions of the code in one result. Fails when a
# file cannot be read: no fingerprint, rather than one that leaves that file out. Left out: the one-time key the
# standalone HTTP test writes next to its fixture while it runs (never committed; left behind if a run dies there).
fingerprint() {
	( cd "$PLUGIN" && sums=$(find src tests -type f ! -path tests/Fixtures/Standalone/http/probe.key -exec md5sum {} +) && printf '%s\n' "$sums" | LC_ALL=C sort | md5sum | cut -c1-32 )
}

# On any exit: the run's directory (its temporary directory goes; its working directory only when empty, else the run
# fails: a test wrote to a relative path), then the lock.
on_exit() {
	rc=$?
	trap - EXIT
	if [ -n "$WORK" ]; then
		cd / || :
		case "$WORK" in
			*/wpcheckpoint-it.*) rm -rf -- "$WORK/tmp" ;;
		esac
		if [ -z "$READY" ]; then
			rmdir "$WORK/cwd" "$WORK" 2>/dev/null # Never used: whatever was made of it goes quietly.
		elif ! rmdir "$WORK/cwd" 2>/dev/null; then
			echo "The suite left files in its working directory, $WORK/cwd (kept to be looked at): a test wrote to a relative path." >&2
			[ "$rc" -eq 0 ] && rc=1
		elif ! rmdir "$WORK" 2>/dev/null; then
			echo "The run's temporary directory, $WORK/tmp, could not be removed entirely." >&2
		fi
	fi
	if [ -n "$BEFORE" ]; then
		if ! AFTER=$(fingerprint); then
			echo "This run is not valid: the files under src/ and tests/ could not be read again at its end, so it cannot be shown that they stayed as they were." >&2
			rc=70
		elif [ "$AFTER" != "$BEFORE" ]; then
			echo "This run is not valid: files under src/ or tests/ changed while it ran, so its result mixes two versions of the code. Run it again on code that stays as it is." >&2
			rc=70
		fi
	fi
	if [ -n "$RAN" ]; then
		if [ -n "$PARTIAL" ]; then
			echo "Integration run summary: PARTIAL run (${PARTIAL# }). Not evidence that the code is ready: that takes a run at the default counts on the head commit." >&2
		else
			echo "Integration run summary: default counts." >&2
		fi
		if [ -n "$PRERELEASE" ]; then
			echo "Integration run summary: on WordPress $PRERELEASE, before its release. Not evidence that the code is ready: that takes a run on a released WordPress under the test library of its version." >&2
		fi
	fi
	if [ -n "$NAMED" ]; then
		: > "$LOCK" # This run's name out; the kernel lets the lock go as the descriptor closes.
	fi
	exit "$rc"
}
trap on_exit EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

if ! command -v flock >/dev/null 2>&1; then
	echo "flock is needed to keep integration runs from overlapping (util-linux, or BusyBox's flock)." >&2
	exit 1
fi
if ! command -v md5sum >/dev/null 2>&1; then
	echo "md5sum is needed to tell whether src/ and tests/ changed during the run (coreutils, or BusyBox's md5sum)." >&2
	exit 1
fi
# Tried in a subshell first: a redirection that fails on exec ends the shell itself.
if ( exec 9>>"$LOCK" ) 2>/dev/null; then
	exec 9>>"$LOCK"
	WRITABLE=1
elif ( exec 9<"$LOCK" ) 2>/dev/null; then
	exec 9<"$LOCK" # Another user's lock file: locked all the same, without this run's name in it.
	WRITABLE=""
else
	echo "The lock file $LOCK can be neither written nor read; runs cannot be kept from overlapping." >&2
	exit 1
fi
if ! flock -n 9; then
	HOLDER=$(sed -n 1p "$LOCK" 2>/dev/null)
	SINCE=$(sed -n 2p "$LOCK" 2>/dev/null)
	echo "Another integration run is in progress (lock $LOCK, which names process ${HOLDER:-unknown}, started ${SINCE:-unknown}; a run that has only just started may not have written its name yet). Runs share the tests database; wait until it ends, or stop it (its PHPUnit too, if its shell was killed)." >&2
	exit 75
fi
HELD=1
# This run's ID: names its probe directory (tests/Fixtures/ProbeDir.php), recorded in the lock with its name.
RUN_ID=$(od -An -N8 -tx1 /dev/urandom | tr -d ' \n')
case "$RUN_ID" in
	????????????????) ;;
	*) RUN_ID="" ;;
esac
case "$RUN_ID" in
	"" | *[!0-9a-f]*) echo "No run ID could be made (od and /dev/urandom are needed)." >&2; exit 1 ;;
esac
STALE_RUN_ID=""
if [ -s "$LOCK" ]; then
	STALE_RUN_ID=$(sed -n 3p "$LOCK" 2>/dev/null)
	case "$STALE_RUN_ID" in
		????????????????) case "$STALE_RUN_ID" in *[!0-9a-f]*) STALE_RUN_ID="" ;; esac ;;
		*) STALE_RUN_ID="" ;;
	esac
	PROBE=""
	[ -n "$STALE_RUN_ID" ] && PROBE=" Its probe directory (wp-content/wpcheckpoint-it-probe.$STALE_RUN_ID) is removed as this run starts."
	echo "Taking over the lock of an integration run that ended without releasing it: process $(sed -n 1p "$LOCK" 2>/dev/null), started $(sed -n 2p "$LOCK" 2>/dev/null). Its run directory (wpcheckpoint-it.*) may be left in its temporary directory.$PROBE The tables it left (the restore's, and its tests' fixture tables such as swt_*) are listed and removed as the suite starts; storage directories it left in wp-content are listed." >&2
fi
if [ -n "$WRITABLE" ]; then
	printf '%s\n%s\n%s\n' "$$" "$(date -u '+%Y-%m-%d %H:%M:%S UTC')" "$RUN_ID" > "$LOCK"
	NAMED=1
fi

WORK=$(mktemp -d "${TMPDIR:-/tmp}/wpcheckpoint-it.XXXXXX") || { WORK=""; exit 1; }
mkdir "$WORK/cwd" "$WORK/tmp" || exit 1
READY=1
for setting in $COVERAGE; do
	name=${setting%%=*}
	eval "value=\${$name-}" # A name from COVERAGE above, never from outside.
	if [ -n "$value" ] && [ "$value" != "${setting#*=}" ]; then
		PARTIAL="$PARTIAL $name=$value instead of ${setting#*=};"
	fi
done
PARTIAL=${PARTIAL%;}
BEFORE=$(fingerprint) || { BEFORE=""; echo "The files under src/ and tests/ could not all be read; the run could not tell whether they change during it." >&2; exit 1; }

# A path relative to the plugin's directory, made absolute.
absolute() {
	case "$1" in
		/*) printf '%s' "$1" ;;
		*) printf '%s' "$PLUGIN/$1" ;;
	esac
}

# An output's path relative to the test output directory, made absolute, with the run's stamp in its name; with no
# such directory, or with that name there already, the run stops.
output() {
	case "$1" in
		/*) printf '%s' "$1" ;;
		*)
			if [ ! -d "$OUTPUT" ]; then
				echo "The output $1 would go to the test output directory $OUTPUT, which is not there (.wp-env.json maps ../wp-checkpoint-test-output beside the plugin's repository; WPCHECKPOINT_TEST_OUTPUT_DIR names another)." >&2
				return 1
			fi
			case "${1##*/}" in
				?*.*) stamped="${1%.*}-$STAMP.${1##*.}" ;;
				*) stamped="$1-$STAMP" ;;
			esac
			stamped="$(CDPATH='' cd -- "$OUTPUT" && pwd)/$stamped"
			if [ -e "$stamped" ] || [ -L "$stamped" ]; then
				echo "The output $stamped is there already; nothing is written over, and the run does not start." >&2
				return 1
			fi
			printf '%s' "$stamped"
			;;
	esac
}

ARGS=""
NEXT="" # What the argument before asked of this one: "path" (an input: make it absolute), "output" (to the test output directory) or "value" (leave it).
for arg in "$@"; do
	if [ "$NEXT" = path ]; then
		arg=$(absolute "$arg")
		NEXT=""
	elif [ "$NEXT" = output ]; then
		arg=$(output "$arg") || exit 1
		NEXT=""
	elif [ "$NEXT" = value ]; then
		NEXT=""
	else
		case "$arg" in
			--log-*=* | --testdox-html=* | --testdox-text=* | --testdox-xml=* | --coverage-clover=* | --coverage-cobertura=* | --coverage-crap4j=* | --coverage-html=* | --coverage-php=* | --coverage-xml=* | --coverage-cache=* | --cache-result-file=* | --list-tests-xml=* | --dump-xdebug-filter=*)
				value=$(output "${arg#*=}") || exit 1
				arg="${arg%%=*}=$value"
				;;
			--coverage-filter=* | --bootstrap=* | --whitelist=* | --prepend=*)
				arg="${arg%%=*}=$(absolute "${arg#*=}")"
				;;
			--log-* | --testdox-html | --testdox-text | --testdox-xml | --cache-result-file | --coverage-clover | --coverage-cobertura | --coverage-crap4j | --coverage-html | --coverage-php | --coverage-xml | --coverage-cache | --list-tests-xml | --dump-xdebug-filter)
				NEXT=output
				;;
			--coverage-filter | --bootstrap | --whitelist | --prepend)
				NEXT=path
				;;
			--filter | --group | --exclude-group | --testsuite | --covers | --uses | -d | --printer | --test-suffix | --order-by | --random-order-seed | --columns | --loader | --repeat | --extensions | --testdox-group | --testdox-exclude-group | --include-path | --default-time-limit | --atleast-version | -c | --configuration)
				NEXT=value
				;;
			-*) ;;
			*)
				# A test file or directory, named as from the plugin's directory.
				if [ -e "$PLUGIN/$arg" ]; then
					arg=$(absolute "$arg")
				fi
				;;
		esac
	fi
	ARGS="$ARGS '$(printf '%s' "$arg" | sed "s/'/'\\\\''/g")'"
done

# The WP-CLI the tests start ("wp" on the PATH), said first: its version decides what some of them can look at.
# WPCHECKPOINT_TEST_WP_CLI names a pinned version instead of the container's own: the phar bin/wp-cli-pinned.sh
# fetched into the test output directory, checked again here (its SHA-512) and put first on the PATH. Not there, not
# the pinned content, or not saying that version: the run does not start.
echo "Result files of this run: $STAMP in their names (those named by a relative path)." >&2
OWN_WP=$(command -v wp 2>/dev/null || true)
if [ -n "${WPCHECKPOINT_TEST_WP_CLI:-}" ]; then
	PINNED=$(sh "$PLUGIN/bin/wp-cli-pinned.sh" --verify "$WPCHECKPOINT_TEST_WP_CLI" "$OUTPUT") || exit 1
	PATH="$PINNED:$PATH"
	export PATH
fi
if WP=$(command -v wp 2>/dev/null) && [ -n "$WP" ]; then
	# The line of its standard output that names the version (a notice of PHP's may come before it).
	SAID=$(wp --version 2>/dev/null | sed -n '/^WP-CLI /{p;q;}')
	echo "WP-CLI of this run: ${SAID:-no answer to --version} ($WP)" >&2
	if [ -n "${WPCHECKPOINT_TEST_WP_CLI:-}" ] && [ "$SAID" != "WP-CLI $WPCHECKPOINT_TEST_WP_CLI" ]; then
		echo "The pinned WP-CLI $WPCHECKPOINT_TEST_WP_CLI was asked for, and wp says otherwise; the run does not start." >&2
		exit 1
	fi
else
	echo "WP-CLI of this run: none (no wp on the PATH)." >&2
fi

# A WP-CLI older than 2.12, for the test that the plugin's commands refuse to run under it (WpCliMinimumTest), handed
# to the tests as WPCHECKPOINT_TEST_OLD_WP and said here. WPCHECKPOINT_TEST_OLD_WP_CLI names a pinned version (checked
# as above: not there, not the pinned content, not saying that version, or not older than 2.12, and the run does not
# start); without it, the container's own wp when that is older than 2.12 (the PHP 7.4 image's 2.7.1), as it was before
# a pinned one went first on the PATH. None: that test is skipped, or fails where WPCHECKPOINT_TEST_NEEDS_OLD_WP_CLI=1.
WPCHECKPOINT_TEST_OLD_WP=""
if [ -n "${WPCHECKPOINT_TEST_OLD_WP_CLI:-}" ]; then
	OLD_DIR=$(sh "$PLUGIN/bin/wp-cli-pinned.sh" --verify "$WPCHECKPOINT_TEST_OLD_WP_CLI" "$OUTPUT") || exit 1
	WPCHECKPOINT_TEST_OLD_WP="$OLD_DIR/wp"
elif [ -n "$OWN_WP" ]; then
	WPCHECKPOINT_TEST_OLD_WP=$OWN_WP
fi
if [ -n "$WPCHECKPOINT_TEST_OLD_WP" ]; then
	OLD_SAID=$("$WPCHECKPOINT_TEST_OLD_WP" --version 2>/dev/null | sed -n '/^WP-CLI /{p;q;}')
	OLD_VERSION=${OLD_SAID#WP-CLI }
	if [ -n "$OLD_VERSION" ] && php -r 'exit( version_compare( $argv[1], "2.12.0", "<" ) ? 0 : 1 );' "$OLD_VERSION"; then
		echo "Older WP-CLI of this run: $OLD_SAID ($WPCHECKPOINT_TEST_OLD_WP)" >&2
	elif [ -n "${WPCHECKPOINT_TEST_OLD_WP_CLI:-}" ]; then
		echo "The pinned WP-CLI $WPCHECKPOINT_TEST_OLD_WP_CLI was asked for as one older than 2.12, and it says ${OLD_SAID:-nothing}; the run does not start." >&2
		exit 1
	else
		WPCHECKPOINT_TEST_OLD_WP=""
	fi
fi
if [ -z "$WPCHECKPOINT_TEST_OLD_WP" ]; then
	if [ -n "$OWN_WP" ]; then
		echo "Older WP-CLI of this run: none (the container's own wp is not older than 2.12, and WPCHECKPOINT_TEST_OLD_WP_CLI names none)." >&2
	else
		echo "Older WP-CLI of this run: none (no wp of the container's own, and WPCHECKPOINT_TEST_OLD_WP_CLI names none)." >&2
	fi
fi
export WPCHECKPOINT_TEST_OLD_WP

# The WordPress test library is the one of the WordPress the tests load, or the run does not start (status 78): a
# library of another version tests another WordPress than the one that is there (a newer library puts the options
# back after every class; an older one does not). What says the library's version is not in the container (only its
# tests/phpunit is mounted): bin/wp-env-run.sh reads it on the host, twice (the tag checked out and the version in
# package.json), and hands both on. WordPress's is read from its version.php. All three must be versions and the same
# one, "X.Y" of WordPress being "X.Y.0"; a reading that is not there, or a library named by WP_TESTS_DIR that is not
# the one wp-env mounts (the readings are not of it), cannot be judged and is refused as well.
# (WPCHECKPOINT_TEST_CORE_VERSION_FILE names another version.php, for this script's own test.)
#
# A WordPress before its release (a nightly build: "X.Y-alpha-…", "X.Y-beta…", "X.Y-RC…") has no library of its
# version: wp-env checks out the branch its tests are on at that moment, which has no tag. Such a run starts only when
# asked for by name, WPCHECKPOINT_TEST_ALLOW_PRERELEASE=1 (the weekly workflow on the nightly build sets it, and
# nothing else does), and only with what goes with it: no tag, and a package.json that says X.Y.0. The build and the
# library are not shown to be of the same moment, and the run's summary says that it is not evidence that the code is
# ready. With a release the variable changes nothing.
LIBRARY_MOUNT=/wordpress-phpunit
LIBRARY_UPDATE="To put them in step, on the host, in the repository wp-env runs from and with the port variables this machine uses: npx wp-env start --update (it replaces the WordPress directories of both sites, what is in their wp-content with them; the databases stay). Runs are started through bin/wp-env-run.sh, which reads the library's version."
CORE_FILE=${WPCHECKPOINT_TEST_CORE_VERSION_FILE:-$PLUGIN/../../../wp-includes/version.php}
LIBRARY_TAG=${WPCHECKPOINT_TEST_LIBRARY_TAG:-}
LIBRARY_PACKAGE=${WPCHECKPOINT_TEST_LIBRARY_PACKAGE:-}
CORE=$(sed -n "s/^\$wp_version = '\([^']*\)';.*/\1/p" "$CORE_FILE" 2>/dev/null)
is_release() {
	printf '%s\n' "$1" | grep -Eq '^[0-9]+\.[0-9]+\.[0-9]+$' && [ "$(printf '%s\n' "$1" | grep -c .)" -eq 1 ]
}
is_prerelease() {
	printf '%s\n' "$1" | grep -Eq '^[0-9]+\.[0-9]+-(alpha|beta|RC)[0-9A-Za-z.-]*$' && [ "$(printf '%s\n' "$1" | grep -c .)" -eq 1 ]
}
case "$CORE" in
	*.*.*) CORE_FULL=$CORE ;;
	*) CORE_FULL=$CORE.0 ;;
esac
echo "WordPress test library of this run: tag ${LIBRARY_TAG:-not given}, package.json ${LIBRARY_PACKAGE:-not given}; WordPress ${CORE:-not read} ($CORE_FILE)" >&2
if [ -n "${WP_TESTS_DIR:-}" ] && [ "$WP_TESTS_DIR" != "$LIBRARY_MOUNT" ]; then
	echo "WP_TESTS_DIR names a test library ($WP_TESTS_DIR) that is not the one wp-env mounts ($LIBRARY_MOUNT): the version read on the host is not its version, so it cannot be told whether it is the library of this WordPress; the run does not start." >&2
	exit 78
elif [ "${WPCHECKPOINT_TEST_ALLOW_PRERELEASE:-}" = 1 ] && is_prerelease "$CORE"; then
	if [ -n "$LIBRARY_TAG" ]; then
		echo "WordPress is $CORE, before its release, and the WordPress test library is at a tag ($LIBRARY_TAG): a release's library is not the one of a WordPress before its release; the run does not start." >&2
		exit 78
	elif [ "$LIBRARY_PACKAGE" != "${CORE%%-*}.0" ]; then
		echo "WordPress is $CORE, before its release, and the WordPress test library's package.json says ${LIBRARY_PACKAGE:-nothing}, not ${CORE%%-*}.0: the tests would run under the library of another version; the run does not start." >&2
		exit 78
	fi
	PRERELEASE=$CORE
	echo "WordPress $CORE is before its release, and the run was asked for by name (WPCHECKPOINT_TEST_ALLOW_PRERELEASE=1): it starts under the library its branch has now, and is not evidence that the code is ready." >&2
elif [ -z "$LIBRARY_TAG" ] || [ -z "$LIBRARY_PACKAGE" ]; then
	echo "The version of the WordPress test library was not given (WPCHECKPOINT_TEST_LIBRARY_TAG and WPCHECKPOINT_TEST_LIBRARY_PACKAGE, both): it cannot be told whether it is the library of this WordPress; the run does not start. $LIBRARY_UPDATE" >&2
	exit 78
elif ! is_release "$LIBRARY_TAG" || ! is_release "$LIBRARY_PACKAGE"; then
	echo "What was given as the version of the WordPress test library is not a release's version (X.Y.Z): it cannot be told whether it is the library of this WordPress; the run does not start. $LIBRARY_UPDATE" >&2
	exit 78
elif [ "$LIBRARY_TAG" != "$LIBRARY_PACKAGE" ]; then
	echo "The two readings of the WordPress test library's version do not agree (the tag checked out and its package.json): it cannot be told which library it is; the run does not start. $LIBRARY_UPDATE" >&2
	exit 78
elif ! is_release "$CORE_FULL"; then
	echo "WordPress's version could not be read as a release's (X.Y or X.Y.Z) from $CORE_FILE: it cannot be told whether the test library is the one of this WordPress; the run does not start." >&2
	exit 78
elif [ "$LIBRARY_TAG" != "$CORE_FULL" ]; then
	echo "The WordPress test library is $LIBRARY_TAG and WordPress is $CORE: the tests would run under the library of another version; the run does not start. $LIBRARY_UPDATE" >&2
	exit 78
fi

php "$PLUGIN/tests/Fixtures/maintenance-precheck.php"
PRECHECK=$?
if [ "$PRECHECK" -eq 76 ] || [ "$PRECHECK" -eq 77 ]; then
	exit "$PRECHECK"
elif [ "$PRECHECK" -ne 0 ]; then
	echo "The check of the test site's maintenance files failed (status $PRECHECK); the run does not start." >&2
	exit 1
fi
php "$PLUGIN/tests/Fixtures/leftovers-precheck.php"
PRECHECK=$?
if [ "$PRECHECK" -eq 77 ]; then
	exit 77
elif [ "$PRECHECK" -ne 0 ]; then
	echo "The check of what an earlier run left in the test site's files failed (status $PRECHECK); the run does not start." >&2
	exit 1
fi
php "$PLUGIN/tests/Fixtures/jobs-table-precheck.php"
PRECHECK=$?
if [ "$PRECHECK" -eq 77 ]; then
	exit 77
elif [ "$PRECHECK" -ne 0 ]; then
	echo "The check of the tests database's jobs table failed (status $PRECHECK); the run does not start." >&2
	exit 1
fi
php "$PLUGIN/tests/Fixtures/plugin-entries.php" "$PLUGIN"

cd "$WORK/cwd" || exit 1
eval "set -- $ARGS"
RAN=1
TMPDIR="$WORK/tmp" WPCHECKPOINT_TEST_RUN_TMP="$WORK/tmp" WPCHECKPOINT_TEST_RUN_ID="$RUN_ID" WPCHECKPOINT_TEST_STALE_RUN_ID="$STALE_RUN_ID" WPCHECKPOINT_TEST_SUITE=integration php "$PHPUNIT" -c "$CONFIG" --testsuite integration "$@"
exit $?
