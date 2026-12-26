#!/usr/bin/env bash
# Build the plugin package in build/wp-checkpoint, then check what was built.
# The package holds the paths in SHIP and nothing else from the repository.
# It is what `npm run check:plugin` and the Plugin Check CI job inspect.
#
# The check runs on the built tree itself, with the same list: every top-level
# entry is one of SHIP, and nowhere in it is a symbolic link, a vendor
# directory (the plugin has no Composer dependencies at runtime) or a name
# beginning with a dot (.claude, .git, .DS_Store). A package that fails the
# check is reported entry by entry and the script exits with status 1.
#
# Before anything is copied, git is asked what under those paths it does not
# track, ignored files among them (a log or an editor's copy inside src/): a
# directory is copied whole, so such a file would ship. Each one is named, the
# script exits with status 1, and no package is left in build/. The same when
# the repository is not a git work tree of its own (no git, no .git, or a
# directory inside another repository's work tree): what is tracked cannot be
# told there, so nothing is built unless --no-git says to ship the listed
# paths as they are. Not looked at: a tracked file that was changed or
# deleted, and an empty directory (git lists files).
#
#   bash bin/build-dist.sh               build, then check the package
#   bash bin/build-dist.sh --no-git      the same, without asking git what is tracked
#   bash bin/build-dist.sh --check DIR   check an already built package only
set -euo pipefail

# git's own environment is not the build's: started from a hook, git would be
# asked about the hook's repository (GIT_DIR), whatever directory this is.
for name in $(env | sed -n 's/^\(GIT_[A-Za-z0-9_]*\)=.*/\1/p'); do
	unset "$name"
done

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DEST="${ROOT}/build/wp-checkpoint"

# What the plugin ships. A directory is shipped with everything in it, as it is.
SHIP=(wp-checkpoint.php uninstall.php readme.txt LICENSE src assets)

failed=0
refuse() {
	echo "Not allowed in the package: ${1} (${2})" >&2
	failed=1
}

# Check the package in $1; status 1 when anything in it is not allowed.
check_package() {
	local dir="$1" path name entry shipped
	if [ ! -d "${dir}" ] || [ -L "${dir}" ]; then
		echo "No package to check: ${dir}" >&2
		return 1
	fi
	failed=0
	shopt -s dotglob nullglob
	for path in "${dir}"/*; do
		name="${path##*/}"
		shipped=0
		for entry in "${SHIP[@]}"; do
			if [ "${name}" = "${entry}" ]; then
				shipped=1
			fi
		done
		if [ "${shipped}" -eq 0 ]; then
			refuse "${name}" "not one of the paths the plugin ships"
		fi
	done
	shopt -u dotglob nullglob
	while IFS= read -r -d '' path; do
		refuse "${path#"${dir}"/}" "a symbolic link"
	done < <(find "${dir}" -mindepth 1 -type l -print0)
	while IFS= read -r -d '' path; do
		refuse "${path#"${dir}"/}" "a vendor directory: the plugin has no Composer dependencies at runtime"
	done < <(find "${dir}" -mindepth 1 -name vendor -print0 -prune)
	while IFS= read -r -d '' path; do
		refuse "${path#"${dir}"/}" "a name beginning with a dot"
	done < <(find "${dir}" -mindepth 1 -name '.*' -print0 -prune)
	if [ "${failed}" -ne 0 ]; then
		echo "The package in ${dir} is not one to ship (see above)." >&2
		return 1
	fi
	return 0
}

if [ "${1:-}" = "--check" ]; then
	if [ -z "${2:-}" ]; then
		echo "Usage: bash bin/build-dist.sh --check DIR" >&2
		exit 2
	fi
	check_package "$2"
	echo "Checked ${2}"
	exit 0
fi

# Whether everything under the listed paths is tracked by git; status 1, with
# each file that is not (or the reason git cannot say) named, otherwise.
all_tracked() {
	local top list path found=0
	if ! command -v git > /dev/null 2>&1; then
		echo "No git here, so what is tracked under the listed paths cannot be told: nothing is built. To ship the listed paths as they are: bash bin/build-dist.sh --no-git" >&2
		return 1
	fi
	if ! top="$(git -C "${ROOT}" rev-parse --show-toplevel 2>&1)"; then
		echo "Not a git work tree, so what is tracked under the listed paths cannot be told: ${ROOT}" >&2
		echo "git said: ${top}" >&2
		echo "Nothing is built. To ship the listed paths as they are: bash bin/build-dist.sh --no-git" >&2
		return 1
	fi
	# By real paths: the same directory may be spelled in two ways.
	if [ ! -d "${top}" ] || [ "$(cd "${top}" && pwd -P)" != "$(cd "${ROOT}" && pwd -P)" ]; then
		echo "Not a git work tree of its own (it is inside the one at ${top}), so what is tracked under the listed paths is not asked: ${ROOT}" >&2
		echo "Nothing is built. To ship the listed paths as they are: bash bin/build-dist.sh --no-git" >&2
		return 1
	fi
	list="$(mktemp)"
	# Without --exclude-standard: the ignored files are listed with the other untracked ones.
	if ! git -C "${ROOT}" ls-files --others -z -- "${SHIP[@]}" > "${list}"; then
		rm -f "${list}"
		echo "git could not list what it does not track under the listed paths: nothing is built." >&2
		return 1
	fi
	while IFS= read -r -d '' path; do
		echo "Not tracked by git, so not to be shipped: ${path}" >&2
		found=1
	done < "${list}"
	rm -f "${list}"
	if [ "${found}" -ne 0 ]; then
		echo "Nothing is built: remove these files, or add them to the repository if they belong to the plugin." >&2
		return 1
	fi
	return 0
}

ask_git=1
case "${1:-}" in
	'') ;;
	--no-git) ask_git=0 ;;
	*)
		echo "Usage: bash bin/build-dist.sh [--no-git | --check DIR]" >&2
		exit 2
		;;
esac

rm -rf "${DEST}"
for entry in "${SHIP[@]}"; do
	if [ ! -e "${ROOT}/${entry}" ] && [ ! -L "${ROOT}/${entry}" ]; then
		echo "Not in the repository, so the package cannot be built: ${entry}" >&2
		exit 1
	fi
done
if [ "${ask_git}" -eq 1 ]; then
	all_tracked || exit 1
fi
mkdir -p "${DEST}"
for entry in "${SHIP[@]}"; do
	# Copied as it is: a link stays a link (and is refused below), nothing is followed.
	rsync -a "${ROOT}/${entry}" "${DEST}/"
done

check_package "${DEST}"
echo "Built ${DEST}"
