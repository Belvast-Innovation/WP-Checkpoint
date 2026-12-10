#!/bin/sh
# A PreToolUse hook of Claude Code for its Bash tool (.claude/settings.json): a git command that changes the working
# tree in a way that is hard to take back is refused when it stands in one call with other commands. Run alone, its
# exit status and output are looked at before anything else is run.
#
# The judging is done by claude-git-guard.php beside this file, which reads the tool call (JSON) from standard input.
# Status 0 lets the call through; status 2 refuses it and what was written to the error output is shown. Whatever
# goes wrong here (no php, the other file not there, input that cannot be read or understood) ends with 2: a call
# that could not be judged is not let through.
dir=$(cd "$(dirname "$0")" 2>/dev/null && pwd) || {
	echo "claude-git-guard: its own directory cannot be found; the call is refused." >&2
	exit 2
}
if [ ! -r "${dir}/claude-git-guard.php" ]; then
	echo "claude-git-guard: claude-git-guard.php is not beside the hook; the call is refused." >&2
	exit 2
fi
if ! command -v php >/dev/null 2>&1; then
	echo "claude-git-guard: php is not found; the call is refused." >&2
	exit 2
fi
php "${dir}/claude-git-guard.php"
status=$?
if [ "${status}" -eq 0 ]; then
	exit 0
fi
if [ "${status}" -ne 2 ]; then
	echo "claude-git-guard: the check ended with status ${status}; the call is refused." >&2
fi
exit 2
