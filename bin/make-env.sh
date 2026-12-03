#!/usr/bin/env bash
# Create .env from .env.example, replacing every 'generateme' placeholder
# with its own 64-character random secret.
#
# Usage: bin/make-env.sh [source] [target]
set -euo pipefail

src="${1:-.env.example}"
dest="${2:-.env}"

if [[ -f "$dest" ]]; then
	echo "$dest already exists; leaving it untouched."
	exit 0
fi

random_secret() {
	# 48 random bytes -> base64 -> keep only characters that are safe in .env files.
	head -c 48 /dev/urandom | base64 | tr -d '\n/+=' | cut -c1-64
}

while IFS= read -r line || [[ -n "$line" ]]; do
	if [[ "$line" == *"'generateme'"* ]]; then
		line="${line/generateme/$(random_secret)}"
	fi
	printf '%s\n' "$line"
done <"$src" >"$dest"

chmod 600 "$dest"
echo "Created $dest with fresh salts."
