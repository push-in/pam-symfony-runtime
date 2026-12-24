#!/bin/sh
# The PHP source of PAM's runtime classes (Pam\Http\Server, Request and
# Response), for PHPStan: PAM defines them inside its embedded PHP only.
#
#   tests/tools/fetch-pam-runtime.sh   (PAM_RUNTIME_REF=v2.2.43 by default)
set -eu

ref="${PAM_RUNTIME_REF:-v2.2.43}"
dir="$(cd "$(dirname "$0")/../.." && pwd)/.pam-runtime"
mkdir -p "$dir"
curl --proto '=https' --tlsv1.2 -fsSL \
    "https://raw.githubusercontent.com/push-in/pam/${ref}/runtime/bootstrap.php" \
    -o "$dir/bootstrap.php"
printf '%s\n' "$ref" > "$dir/REF"
echo "PAM runtime source ${ref} in ${dir}"
