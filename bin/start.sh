#!/bin/bash
# Starts the demo site. Data is kept in .local/ between starts. "npm run reset" clears it.
set -e
cd "$(dirname "$0")/.."

PORT="${PORT:-9420}"
DATA="${DATA_DIR:-$PWD/.local/site}"
CONFIG="${CONFIG_DIR:-$PWD/.local/config}"
mkdir -p "$DATA/database" "$DATA/files" "$CONFIG"

# Your keys, if you've added them. Copied, so only this one file is visible to the site.
if [ -z "$CONFIG_DIR" ]; then
	rm -f "$CONFIG/keys.local.php"
	if [ -f keys.local.php ]; then cp keys.local.php "$CONFIG/"; fi
fi

# The AI chat plugin is its own project. Use the copy next to this folder, or download it once.
CHAT="${AI_PLUGIN_DIR:-$PWD/../ai-integration}"
if [ ! -f "$CHAT/ask-this-site.php" ]; then
	CHAT="$PWD/.local/ask-this-site"
	[ -d "$CHAT" ] || git clone --depth 1 https://github.com/aaronwsmith12/ai-integration "$CHAT"
fi

ARGS=()
if [ -n "$EXTRA_MU_PLUGIN" ]; then
	ARGS+=(--mount="$EXTRA_MU_PLUGIN:/wordpress/wp-content/mu-plugins/extra.php")
fi

exec npx --yes @wp-playground/cli@3.1.68 server \
	--port="$PORT" \
	--mount-before-install="$DATA/database:/wordpress/wp-content/database" \
	--mount="$DATA/files:/portal-files" \
	--mount="$CONFIG:/portal-config" \
	--mount="$PWD/demo:/portal-demo" \
	--mount="$PWD/demo/mu-plugin.php:/wordpress/wp-content/mu-plugins/client-portal-demo.php" \
	--mount="$PWD/plugin:/wordpress/wp-content/plugins/client-portal" \
	--mount="$PWD/theme:/wordpress/wp-content/themes/proofmark" \
	--mount="$CHAT:/wordpress/wp-content/plugins/ask-this-site" \
	--blueprint=demo/blueprint.json \
	"${ARGS[@]}"
