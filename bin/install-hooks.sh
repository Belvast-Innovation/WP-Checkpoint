#!/usr/bin/env bash
# Installs bin/hooks/pre-push as the repository's pre-push hook: nothing is pushed that bin/gate.sh has not passed.
#
# Usage: bin/install-hooks.sh            install, or replace an older hook of this plugin
#        bin/install-hooks.sh --check    say nothing; status 0 when the installed hook is bin/hooks/pre-push as it is
#                                        now, 1 when it is not there or differs, 2 when this is not a working copy,
#                                        3 when git would not run it: core.hooksPath names another directory (on the
#                                        standard output then: that setting's value, and nothing else)
#
# The hook goes into the hooks directory of the repository's common directory, so one installation serves the main
# working copy and every linked worktree. It is not part of a clone: run this once after cloning, and again when
# bin/hooks/pre-push changed (bin/gate.sh says so in one line when the installed hook is missing or differs).
#
# A hook that is there and is not this plugin's (it does not hold the line bin/hooks/pre-push is known by) is left
# as it is and the installation is refused: move it away first.
#
# The common directory is read from the working copy's .git (a directory, or the file a linked worktree has, which
# names its own directory, whose "commondir" names the common one). With core.hooksPath set, in the repository's
# configuration or the user's or the system's, git reads that directory for hooks and not this one: git is asked for
# the setting (the one git command run here, and it only reads), and where it names another directory nothing is
# installed and nothing is called installed. Without git on the PATH the setting is not known and taken as not set.

# What names a repository to git in the environment is not this script's: started from a hook, a git command here
# would be answered for the hook's repository, not for this working copy's. What names configuration stays
# (GIT_CONFIG_*): the setting is asked for as a push from here would find it.
for name in $(env | sed -n 's/^\(GIT_[A-Za-z0-9_]*\)=.*/\1/p'); do
	case "$name" in
		GIT_CONFIG_*) ;;
		*) unset "$name" ;;
	esac
done
set -u
REPO="$(CDPATH='' cd -- "$(dirname "$0")/.." && pwd)" || exit 2
SOURCE="$REPO/bin/hooks/pre-push"
# The line a hook of this plugin has, whole (bin/hooks/pre-push): a hook that only mentions it is not one.
MARK='# Installed by bin/install-hooks.sh, which knows a hook of this plugin by this line: wp-checkpoint pre-push hook.'

common=''
if [ -d "$REPO/.git" ]; then
	common="$REPO/.git"
elif [ -f "$REPO/.git" ]; then
	own="$(sed -n 's/^gitdir: //p' "$REPO/.git" | head -n 1)"
	if [ -n "$own" ]; then
		own="$(cd "$REPO" && cd "$own" 2>/dev/null && pwd)"
	fi
	if [ -n "$own" ] && [ -f "$own/commondir" ]; then
		common="$(cd "$own" && cd "$(head -n 1 "$own/commondir")" 2>/dev/null && pwd)"
	fi
fi
if [ -z "$common" ] || [ ! -d "$common" ] || [ ! -f "$common/HEAD" ]; then
	[ "${1:-}" = '--check' ] || echo "install-hooks: $REPO is not a working copy of a git repository (no repository found from its .git)." >&2
	exit 2
fi
target="$common/hooks/pre-push"

# Where git looks for hooks when it is told to look elsewhere: a relative path is one in the working tree.
# Set at all is what counts, an empty value too: git then reads no hooks directory.
elsewhere=''
is_set=0
if command -v git >/dev/null 2>&1 && elsewhere="$(cd "$REPO" && git config --get core.hooksPath 2>/dev/null)"; then
	is_set=1
	case "$elsewhere" in
		'') named='' ;;
		/*) named="$elsewhere" ;;
		'~/'*) named="${HOME:-}/${elsewhere#'~/'}" ;;
		*) named="$REPO/$elsewhere" ;;
	esac
	if [ -n "$named" ]; then
		named="$(cd "$named" 2>/dev/null && pwd -P)"
	fi
	if [ -n "$named" ] && [ "$named" = "$(cd "$common/hooks" 2>/dev/null && pwd -P)" ]; then
		is_set=0
	fi
fi
if [ "$is_set" -eq 1 ]; then
	if [ "${1:-}" = '--check' ]; then
		printf '%s\n' "$elsewhere"
		exit 3
	fi
	echo "install-hooks: core.hooksPath is set to \"$elsewhere\": git runs the hooks of that directory and would not run one installed in $common/hooks. Nothing was installed. Unset it (git config --unset core.hooksPath, with --global where it is the user's), then run this again." >&2
	exit 3
fi

if [ "${1:-}" = '--check' ]; then
	[ -f "$target" ] && [ ! -L "$target" ] && [ -x "$target" ] && cmp -s "$SOURCE" "$target" && exit 0
	exit 1
fi
if [ "$#" -ne 0 ]; then
	echo "Usage: bin/install-hooks.sh [--check]" >&2
	exit 64
fi
if [ ! -f "$SOURCE" ]; then
	echo "install-hooks: $SOURCE is not there." >&2
	exit 1
fi
if [ -e "$target" ] || [ -L "$target" ]; then
	if [ -f "$target" ] && [ ! -L "$target" ] && [ -x "$target" ] && cmp -s "$SOURCE" "$target"; then
		echo "install-hooks: the pre-push hook is installed and is bin/hooks/pre-push as it is now ($target)."
		exit 0
	fi
	if [ ! -f "$target" ] || [ -L "$target" ] || ! grep -qxF "$MARK" "$target"; then
		echo "install-hooks: $target is there and is not this plugin's hook; it was left as it is. Move it away, then run this again." >&2
		exit 1
	fi
fi
mkdir -p "$common/hooks" || exit 1
# Written beside it and moved into place: a push never runs half a hook.
new="$target.new.$$"
cp "$SOURCE" "$new" && chmod 755 "$new" && mv -f "$new" "$target"
status=$?
if [ "$status" -ne 0 ]; then
	echo "install-hooks: the hook could not be written to $target." >&2
	exit 1
fi
echo "install-hooks: installed bin/hooks/pre-push as $target."
exit 0
