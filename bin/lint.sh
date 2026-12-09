#!/usr/bin/env bash
# php -l over all PHP files of the plugin.
set -euo pipefail
cd "$(dirname "$0")/.."
status=0
while IFS= read -r -d '' file; do
	php -l "$file" >/dev/null || status=1
done < <(find . -name '*.php' -not -path './vendor/*' -not -path './.git/*' -print0)
exit $status
