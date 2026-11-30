#!/bin/sh
# CI only: stands in for sendmail. PHP's mail() pipes the complete message to stdin;
# every call becomes one file in the directory given as first argument.
#
# This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
dir="$1"
mkdir -p "$dir"
cat > "$dir/mail-$(date +%s%N)-$$.eml"
exit 0
