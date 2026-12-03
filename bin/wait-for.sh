#!/bin/sh
# Wait for something started elsewhere to end: a process, by its ID, or a line a command writes when it is done, in a
# file. The one way to wait; no loop is written for the occasion.
#
#   sh bin/wait-for.sh --pid <process ID> [--timeout <seconds>] [--every <seconds>]
#   sh bin/wait-for.sh --marker <file> <text> [--timeout <seconds>] [--every <seconds>]
#
# --pid ends when no process has that ID any more (asked of the kernel with signal 0; a process of another user counts
# as there, and so does one that has ended and whose parent has not yet collected it: wait for a process whose parent
# does). --marker ends when a line of the file contains the text, taken literally (one line's text; a last line that
# is not ended yet counts); the file need not be there yet.
# Status 0 when what was waited for came, 124 when the time was up first (by default 3600 seconds; 0 waits without an
# end), 2 for arguments that are not understood (numbers are plain decimal ones, without a leading zero). Looked at
# every 5 seconds unless --every says otherwise.
#
# Processes are never looked up by name or by command line: such a search finds the command that makes it (a loop on
# `pgrep -f "<words>"` has those words in its own command line and never ends).
MODE=""
PID=""
FILE=""
TEXT=""
TIMEOUT=3600
EVERY=5

usage() {
	echo "Usage: sh bin/wait-for.sh --pid <process ID> | --marker <file> <text>  [--timeout <seconds>] [--every <seconds>]" >&2
	exit 2
}

while [ "$#" -gt 0 ]; do
	case "$1" in
		--pid)
			[ "$#" -ge 2 ] && [ -z "$MODE" ] || usage
			MODE=pid
			PID=$2
			shift 2
			;;
		--marker)
			[ "$#" -ge 3 ] && [ -z "$MODE" ] || usage
			MODE=marker
			FILE=$2
			TEXT=$3
			shift 3
			;;
		--timeout)
			[ "$#" -ge 2 ] || usage
			TIMEOUT=$2
			shift 2
			;;
		--every)
			[ "$#" -ge 2 ] || usage
			EVERY=$2
			shift 2
			;;
		*) usage ;;
	esac
done
[ -n "$MODE" ] || usage
# Plain decimal numbers of a size every shell counts with: no leading zero (read as octal by some), nine digits at most.
case "$TIMEOUT" in "" | *[!0-9]* | 0?* | ??????????*) usage ;; esac
case "$EVERY" in "" | *[!0-9]* | 0* | ??????*) usage ;; esac
if [ "$MODE" = pid ]; then
	case "$PID" in "" | *[!0-9]* | 0* | ???????????*) usage ;; esac
else
	[ -n "$FILE" ] && [ -n "$TEXT" ] || usage
	# One line's text: with a line break in it, each of its lines would be looked for on its own.
	case "$TEXT" in *"
"*) usage ;; esac
fi

# Whether what is waited for has come.
came() {
	if [ "$MODE" = pid ]; then
		# Signal 0 reaches a process that is there. Refused for one of another user ("not permitted"): that one is there too.
		if kill -0 "$PID" 2>/dev/null; then
			return 1
		fi
		case "$(LC_ALL=C kill -0 "$PID" 2>&1)" in
			*ermitted*) return 1 ;;
		esac
		return 0
	fi
	[ -f "$FILE" ] && grep -qF -- "$TEXT" "$FILE"
}

WAITED=0
while ! came; do
	if [ "$TIMEOUT" -gt 0 ] && [ "$WAITED" -ge "$TIMEOUT" ]; then
		if [ "$MODE" = pid ]; then
			echo "Process $PID is still there after $WAITED seconds." >&2
		else
			echo "No line of $FILE has the text after $WAITED seconds." >&2
		fi
		exit 124
	fi
	sleep "$EVERY"
	WAITED=$((WAITED + EVERY))
done
exit 0
