#!/bin/sh
# A PreToolUse hook of Claude Code for its Bash tool (.claude/settings.json): a git command that changes the working
# tree in a way that is hard to take back is refused when it stands in one call with other commands. Run alone, its
# exit status and output are looked at before anything else is run. A command that edits a file in place (sed -i,
# perl -i, ruby -i, awk -i inplace) is refused alone or not: files are changed with the Edit and Write tools.
#
# The call (JSON) is read from standard input, once, here. A call whose text has none of the words "git", "sed",
# "perl", "ruby" and "awk" in it is none of this hook's and is let through at once (status 0), whatever else is
# wrong: a working copy checked out at a commit that does not have the hook's other file, or a machine without php,
# must not stop every command, the one that would put it right among them. A call that has one of the words is
# judged by claude-git-guard.php beside this file. Status 2 refuses the call and what was written to the error output
# is shown. For a call with one of the words, whatever goes wrong here (no php, the other file not there, a judging
# that fails) ends with 2: it could not be judged, and is not let through; the message says how to go on.
input=$(cat) || {
	echo "claude-git-guard: the tool call could not be read from standard input; the call is refused." >&2
	exit 2
}
case "${input}" in
	*git*|*sed*|*perl*|*ruby*|*awk*) ;;
	*) exit 0 ;;
esac
refused='a call that names git, sed, perl, ruby or awk is refused.'
recover='To go on: run a command without the words git, sed, perl, ruby and awk in it (they are let through), or put the hook right: its files are bin/hooks/claude-git-guard.sh and bin/hooks/claude-git-guard.php of the commit that .claude/settings.json was read from, and it needs php.'
dir=$(cd "$(dirname "$0")" 2>/dev/null && pwd) || {
	echo "claude-git-guard: its own directory cannot be found; ${refused} ${recover}" >&2
	exit 2
}
if [ ! -r "${dir}/claude-git-guard.php" ]; then
	echo "claude-git-guard: claude-git-guard.php is not beside the hook (a commit without it may be checked out); ${refused} ${recover}" >&2
	exit 2
fi
if ! command -v php >/dev/null 2>&1; then
	echo "claude-git-guard: php is not found; ${refused} ${recover}" >&2
	exit 2
fi
printf '%s' "${input}" | php "${dir}/claude-git-guard.php"
status=$?
if [ "${status}" -eq 0 ]; then
	exit 0
fi
if [ "${status}" -ne 2 ]; then
	echo "claude-git-guard: the check ended with status ${status}; ${refused} ${recover}" >&2
fi
exit 2
