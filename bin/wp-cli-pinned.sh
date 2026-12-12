#!/bin/sh
# A WP-CLI of a pinned version for the integration tests that start real WP-CLI processes: the release's phar, taken
# only when its SHA-512 is the one written here.
#
#   sh bin/wp-cli-pinned.sh <version> [<test output directory>]            fetch (once), check, say the directory
#   sh bin/wp-cli-pinned.sh --verify <version> [<test output directory>]   check what is there, fetch nothing
#
# The phar is kept as "<test output directory>/wp-cli/<version>/wp", executable: that directory, first on the PATH,
# makes it the "wp" the tests find. The directory is printed on standard output. The test output directory is the one
# beside the plugin's repository (../wp-checkpoint-test-output, or WPCHECKPOINT_TEST_OUTPUT), which .wp-env.json maps
# into the containers: fetched on the host, the phar is there for the run in the container, which names the version
# (WPCHECKPOINT_TEST_WP_CLI, bin/test-integration.sh) and checks the file again before it uses it.
#
# A file found there with another content does not pass: it is said, and the script fails (fetching removes it first
# and fetches again; --verify leaves it). The check is of the file as it is when the script reads it: nothing keeps
# the file from being changed afterwards, in a directory the developer can write. A version that is not in PINS is
# refused: add it there with the SHA-512 its release publishes.
#
# WPCHECKPOINT_WP_CLI_PINS, lines of "<version> <sha512>", and WPCHECKPOINT_WP_CLI_URL, a URL with "%s" for the
# version, name other pins and another source. They are there for this script's own test; set in a real run's
# environment they change what "pinned" is for that run.
#
# 2.7.1 is older than the plugin's commands accept (Cli\WpCliVersion): it is pinned for the test that they refuse to
# run under it (WPCHECKPOINT_TEST_OLD_WP_CLI), the WP-CLI the PHP 7.4 image of wp-env has.
PINS="2.7.1 956b5e3e1a076bd5441c082ee754e3ff4517ec965b93c621f455c2bf5719358c36e67d52f676492700b59d42cacb34a50d382535c035f19da7a0b98bc41860de
2.12.0 be928f6b8ca1e8dfb9d2f4b75a13aa4aee0896f8a9a0a1c45cd5d2c98605e6172e6d014dda2e27f88c98befc16c040cbb2bd1bfa121510ea5cdf5f6a30fe8832
3.0.1 1483f4d6e463633adf961044b8dee3d231e74a5b44351cc37705ae42d48314262bd8f026218347211fab8b515d270f678d9665b97359de90c050403c70b6b66d"
URL='https://github.com/wp-cli/wp-cli/releases/download/v%s/wp-cli-%s.phar'

PLUGIN=$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)
VERIFY=""
if [ "${1:-}" = "--verify" ]; then
	VERIFY=1
	shift
fi
VERSION=${1:-}
OUTPUT=${2:-${WPCHECKPOINT_TEST_OUTPUT:-$PLUGIN/../wp-checkpoint-test-output}}
[ -n "${WPCHECKPOINT_WP_CLI_PINS:-}" ] && PINS=$WPCHECKPOINT_WP_CLI_PINS
[ -n "${WPCHECKPOINT_WP_CLI_URL:-}" ] && URL=$WPCHECKPOINT_WP_CLI_URL

case "$VERSION" in
	"" | *[!0-9.]* | .* | *. | *..*)
		echo "Usage: sh bin/wp-cli-pinned.sh [--verify] <version> [<test output directory>] (a version is numbers with dots between them)." >&2
		exit 2
		;;
esac
WANTED=$(printf '%s\n' "$PINS" | while read -r version sum; do
	if [ "$version" = "$VERSION" ]; then
		printf '%s' "$sum"
		break
	fi
done)
case "$WANTED" in
	"" | *[!0-9a-f]*)
		echo "WP-CLI $VERSION is not pinned here (bin/wp-cli-pinned.sh, PINS): add it with the SHA-512 its release publishes." >&2
		exit 2
		;;
esac
if [ "${#WANTED}" -ne 128 ]; then
	echo "The pin of WP-CLI $VERSION is not a SHA-512 (128 hexadecimal digits)." >&2
	exit 2
fi
if ! command -v sha512sum >/dev/null 2>&1; then
	echo "sha512sum is needed to check the phar (coreutils, or BusyBox's sha512sum)." >&2
	exit 1
fi
if [ ! -d "$OUTPUT" ]; then
	echo "The test output directory $OUTPUT is not there." >&2
	exit 1
fi
DIR=$(CDPATH='' cd -- "$OUTPUT" && pwd)/wp-cli/$VERSION
FILE=$DIR/wp

# The SHA-512 of a file ('' when it cannot be read).
sum_of() {
	sums=$(sha512sum "$1" 2>/dev/null) || return 0
	printf '%s' "${sums%% *}"
}

if [ -n "$VERIFY" ]; then
	if [ ! -f "$FILE" ]; then
		echo "No pinned WP-CLI $VERSION at $FILE: fetch it first, on the host: sh bin/wp-cli-pinned.sh $VERSION" >&2
		exit 1
	fi
	FOUND=$(sum_of "$FILE")
	if [ "$FOUND" != "$WANTED" ]; then
		echo "The file $FILE is not WP-CLI $VERSION as pinned (SHA-512 ${FOUND:-not read} instead of $WANTED): it is not used. Fetch it again, on the host: sh bin/wp-cli-pinned.sh $VERSION" >&2
		exit 1
	fi
	if [ ! -x "$FILE" ]; then
		echo "The file $FILE is not executable. Fetch it again, on the host: sh bin/wp-cli-pinned.sh $VERSION" >&2
		exit 1
	fi
	printf '%s\n' "$DIR"
	exit 0
fi

if [ -f "$FILE" ] && [ "$(sum_of "$FILE")" = "$WANTED" ]; then
	chmod 755 "$FILE" || exit 1
	printf '%s\n' "$DIR"
	exit 0
fi
if ! command -v curl >/dev/null 2>&1; then
	echo "curl is needed to fetch the phar." >&2
	exit 1
fi
mkdir -p "$DIR" || exit 1
PART=$DIR/wp.part
if ! rm -f -- "$PART" "$FILE" || [ -e "$FILE" ] || [ -e "$PART" ]; then
	echo "What is at $FILE (or $PART) could not be removed; nothing was fetched." >&2
	exit 1
fi
# shellcheck disable=SC2059 # The format is the URL above (or the test's), with the version twice.
if ! curl -fsSL -o "$PART" "$(printf "$URL" "$VERSION" "$VERSION")"; then
	rm -f -- "$PART"
	echo "WP-CLI $VERSION could not be fetched." >&2
	exit 1
fi
FOUND=$(sum_of "$PART")
if [ "$FOUND" != "$WANTED" ]; then
	rm -f -- "$PART"
	echo "What was fetched is not WP-CLI $VERSION as pinned (SHA-512 ${FOUND:-not read} instead of $WANTED): it was removed and is not used." >&2
	exit 1
fi
chmod 755 "$PART" && mv -f -- "$PART" "$FILE" && [ -f "$FILE" ] || exit 1
printf '%s\n' "$DIR"
