#!/usr/bin/env bash
#
# Run a command in a wp-env container, trying again only when wp-env failed before it started the command because a
# connection it makes on every run (it asks api.wordpress.org about WordPress versions) was closed before it was
# established:
#
#   bin/wp-env-run.sh <arguments of npx wp-env run>
#   bin/wp-env-run.sh tests-cli --env-cwd=wp-content/plugins/wp-checkpoint sh -c '... sh bin/test-integration.sh ...'
#
# That failure ("Socket closed before the connection was established", ERR_SOCKET_CLOSED_BEFORE_CONNECTION) comes
# before wp-env says it is starting the command ("Starting '...' on the ... container"), so nothing ran: it is tried
# again after a wait. Any other failure, and any failure after the command started (whatever its output says), is
# not tried again: the command's own output stays as it was and its exit status is this script's.
#
# Standard error of wp-env and of the command is shown on standard output (the decision reads both, in order).
#
#   WPCHECKPOINT_WPENV_ATTEMPTS        tries at most (default 6)
#   WPCHECKPOINT_WPENV_RETRY_SECONDS   wait between tries (default 20)
#
# Exit status: the last try's (wp-env's, or the command's once it started); 69 when every try failed that way before
# the command started (nothing was run).
#
# The command is given what this script read, on the host, of the WordPress test library wp-env mounts into that
# container (only the library's tests/phpunit is mounted, which says no version; what does is beside it, in wp-env's
# checkout of WordPress/wordpress-develop): "env WPCHECKPOINT_TEST_LIBRARY_TAG=<tag>
# WPCHECKPOINT_TEST_LIBRARY_PACKAGE=<version>" is put before it. The tag is the one tag at the commit checked out (none
# or several: empty); the version is the one in the checkout's package.json. The checkout is tests-WordPress-PHPUnit
# for a container of the tests site (tests-*), WordPress-PHPUnit for the others, in the directory "wp-env status
# --json" names as its install path (asked with the same tries). A reading that could not be made is passed empty and
# said on standard error; nothing is judged here: bin/test-integration.sh compares the two with WordPress's version
# and does not start when they do not agree.

set -uo pipefail

# git's own environment is not this script's: started from a hook it would inherit GIT_DIR, and the tag read below
# would be the hook's repository's.
for name in $(env | sed -n 's/^\(GIT_[A-Za-z0-9_]*\)=.*/\1/p'); do
	unset "$name"
done

attempts="${WPCHECKPOINT_WPENV_ATTEMPTS:-6}"
delay="${WPCHECKPOINT_WPENV_RETRY_SECONDS:-20}"
log="$(mktemp "${TMPDIR:-/tmp}/wpcheckpoint-wp-env-run.XXXXXX")" || exit 1
trap 'rm -f "$log"' EXIT

# A reading as it may go on a command line: a version's characters only, else empty.
plain() {
	case "$1" in
		"" | *[!0-9A-Za-z.+-]*) printf '' ;;
		*) printf '%s' "$1" ;;
	esac
}

tag=""
package=""
install=""
for (( i = 1; i <= attempts; i++ )); do
	if said="$(npx wp-env status --json 2>&1)"; then
		install="$(printf '%s\n' "$said" | node -e '
			let found = "";
			for ( const line of require( "fs" ).readFileSync( 0, "utf8" ).split( "\n" ) ) {
				try {
					const status = JSON.parse( line );
					if ( status && "string" === typeof status.installPath ) {
						found = status.installPath;
					}
				} catch ( e ) {}
			}
			process.stdout.write( found );
		' 2>/dev/null)"
		break
	fi
	if ! printf '%s\n' "$said" | grep -q 'ERR_SOCKET_CLOSED_BEFORE_CONNECTION'; then
		break
	fi
	if [ "$i" -lt "$attempts" ]; then
		sleep "$delay"
	fi
done
if [ -n "$install" ]; then
	case "${1:-}" in
		tests-*) library="$install/tests-WordPress-PHPUnit" ;;
		*) library="$install/WordPress-PHPUnit" ;;
	esac
	# The checkout's own repository or none: git does not look for one above wp-env's directory.
	export GIT_CEILING_DIRECTORIES="$install"
	# Several tags there are several lines, which are not a version's characters.
	tag="$(plain "$(git -C "$library" tag --points-at HEAD 2>/dev/null)")"
	package="$(plain "$(node -e 'const version = require( process.argv[1] ).version; if ( "string" === typeof version ) { process.stdout.write( version ); }' "$library/package.json" 2>/dev/null)")"
fi
if [ -z "$tag" ] || [ -z "$package" ]; then
	echo "The version of the WordPress test library could not be read on the host (tag: ${tag:-none read}; package.json: ${package:-none read}; wp-env's directory: ${install:-not named by wp-env status}). bin/test-integration.sh does not start without both." >&2
fi

# Before the command: after the container and the options of wp-env run that come before it.
args=( "$@" )
at=1
while [ "$at" -lt "${#args[@]}" ]; do
	case "${args[$at]}" in
		--env-cwd | --config) at=$(( at + 2 )) ;;
		--*) at=$(( at + 1 )) ;;
		*) break ;;
	esac
done
if [ "$at" -lt "${#args[@]}" ]; then
	set -- "${args[@]:0:$at}" env "WPCHECKPOINT_TEST_LIBRARY_TAG=$tag" "WPCHECKPOINT_TEST_LIBRARY_PACKAGE=$package" "${args[@]:$at}"
fi

for (( i = 1; i <= attempts; i++ )); do
	npx wp-env run "$@" 2>&1 | tee "$log"
	status=${PIPESTATUS[0]}
	if [ "$status" -eq 0 ] || grep -q "Starting '" "$log" || ! grep -q 'ERR_SOCKET_CLOSED_BEFORE_CONNECTION' "$log"; then
		exit "$status"
	fi
	echo "wp-env did not start the command: a connection was closed before it was established (try $i of $attempts)." >&2
	if [ "$i" -lt "$attempts" ]; then
		sleep "$delay"
	fi
done
echo "wp-env never started the command ($attempts tries, each failed before it started); nothing was run." >&2
exit 69
