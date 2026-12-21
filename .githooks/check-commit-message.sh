#!/bin/sh
# Checks one commit subject line. Used by the commit-msg hook and by CI
# (.github/workflows/pr-checks.yml), so both apply the same rule.
#
# A message must say what changed, in at least three words:
#   good: "Fix logo upload on Safari"   bad: "update", "fix", "wip"
# Merge, revert, fixup and squash commits are left alone.

subject=$(printf '%s' "$1" | sed 's/^[[:space:]]*//;s/[[:space:]]*$//')

case "$subject" in
  "Merge "*|"Revert "*|"fixup! "*|"squash! "*|"amend! "*) exit 0 ;;
esac

words=$(printf '%s\n' "$subject" | wc -w | tr -d ' ')
if [ "$words" -lt 3 ]; then
  echo "Commit message \"$subject\" does not say what changed." >&2
  echo "Write at least three words, for example: \"Fix logo upload on Safari\"." >&2
  exit 1
fi

exit 0
