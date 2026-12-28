#!/bin/bash
# ============================================================================
# FILES VIEWER
# Copyright (C) 2026-27 Lazaros Chalkidis
# License: GPLv3
# =========================================================================

set -euo pipefail
cd "$(dirname "$0")"

PLUGIN_NAME="filesviewer"
AUTHOR="Lazaros Chalkidis"
GIT_URL="https://github.com/Lazaros-Chalkidis/unraid-filesviewer"
RAW_URL="${GIT_URL/github.com/raw.githubusercontent.com}"
PACKAGE_DIR_FINAL="packages"
PACKAGE_DIR_TEMP="package-temp"

BASE_VERSION=$(date +'%Y.%m.%d')
LETTER_SUFFIX="${1:-}"
STAGE_INPUT="${2:-}"
LOCAL_INSTALL="${3:-}"

if [[ "$STAGE_INPUT" == "local" ]]; then
    LOCAL_INSTALL="local"
    STAGE_INPUT=""
fi

if [[ ! "$LETTER_SUFFIX" =~ ^[a-z]?$ ]]; then
    echo "Version suffix must be a single lowercase letter."
    exit 1
fi
if [[ ! "$STAGE_INPUT" =~ ^(dev|release)?$ ]]; then
    echo "Stage must be dev or release."
    exit 1
fi
if [[ ! "$LOCAL_INSTALL" =~ ^(local)?$ ]]; then
    echo "Third argument can only be local."
    exit 1
fi

STAGE_SUFFIX=""
if [[ -n "$STAGE_INPUT" && "$STAGE_INPUT" != "release" ]]; then
    STAGE_SUFFIX="-${STAGE_INPUT}"
fi
VERSION="${BASE_VERSION}${LETTER_SUFFIX}${STAGE_SUFFIX}"

if [[ "$LOCAL_INSTALL" == "local" ]]; then
    BRANCH="local"
    PLUGIN_URL_STRUCTURE=""
elif [[ "$STAGE_INPUT" == "dev" ]]; then
    BRANCH="dev"
    PLUGIN_URL_STRUCTURE="&gitURL;/raw/&branch;/packages/&name;-&version;.txz"
else
    BRANCH="main"
    PLUGIN_URL_STRUCTURE="&gitURL;/releases/download/&version;/&name;-&version;.txz"
fi

CHANGES_BLOCK="$(cat CHANGELOG.md)"
if [[ "$CHANGES_BLOCK" == *"]]>"* ]]; then
    CHANGES_BLOCK="${CHANGES_BLOCK//]]>/]] >}"
    echo "Note: a ]]> in CHANGELOG.md was broken up before going into the plg."
fi

CHANGELOG_TITLE="$(grep -m1 -oE '^# +[A-Za-z ]+' CHANGELOG.md | awk '{print $2, $3}' || true)"
if [[ "$CHANGELOG_TITLE" != "Files Viewer" ]]; then
    echo "CHANGELOG.md title is ${CHANGELOG_TITLE:-missing}, this build is Files Viewer."
    exit 1
fi

CHANGELOG_TOP="$(grep -m1 -oE '^## Version [0-9]{4}\.[0-9]{2}\.[0-9]{2}[a-z]?' CHANGELOG.md | awk '{print $3}' || true)"
if [[ "$BRANCH" == "main" && "$CHANGELOG_TOP" != "${BASE_VERSION}${LETTER_SUFFIX}" ]]; then
    echo "CHANGELOG.md top entry is ${CHANGELOG_TOP:-missing}, this build is ${BASE_VERSION}${LETTER_SUFFIX}."
    exit 1
fi

echo "=============================================="
echo " Files Viewer build"
echo " Version : ${VERSION}"
echo " Branch  : ${BRANCH}"
echo "=============================================="

rm -rf "${PACKAGE_DIR_TEMP}"
PLUGIN_DEST="${PACKAGE_DIR_TEMP}/usr/local/emhttp/plugins/${PLUGIN_NAME}"
mkdir -p "${PLUGIN_DEST}"
cp -R source/* "${PLUGIN_DEST}/"

echo "${VERSION}" > "${PLUGIN_DEST}/VERSION"

find "${PLUGIN_DEST}" -type d -exec chmod 755 {} \;
find "${PLUGIN_DEST}" -type f -exec chmod 644 {} \;

FILENAME="${PLUGIN_NAME}-${VERSION}"
PACKAGE_PATH="${PACKAGE_DIR_FINAL}/${FILENAME}.txz"

echo "Creating package: ${FILENAME}.txz ..."
if [[ "$(tar --version 2>/dev/null)" == *GNU* ]]; then
    TAR_OWNER=(--owner=0 --group=0 --numeric-owner)
else
    TAR_OWNER=(--uid 0 --gid 0 --numeric-owner)
fi
tar "${TAR_OWNER[@]}" -C "${PACKAGE_DIR_TEMP}" -cJf "${PACKAGE_DIR_TEMP}/${FILENAME}.txz" usr

rm -rf "${PACKAGE_DIR_FINAL}"
mkdir -p "${PACKAGE_DIR_FINAL}"
mv "${PACKAGE_DIR_TEMP}/${FILENAME}.txz" "${PACKAGE_PATH}"
echo "Package: $(du -h "${PACKAGE_PATH}" | cut -f1)  ->  ${PACKAGE_PATH}"

if command -v md5sum > /dev/null; then
    PACKAGE_MD5="$(md5sum "${PACKAGE_PATH}" | cut -d' ' -f1)"
elif command -v md5 > /dev/null; then
    PACKAGE_MD5="$(md5 -q "${PACKAGE_PATH}")"
else
    echo "Neither md5sum nor md5 found, cannot write the package checksum."
    exit 1
fi
echo "MD5: ${PACKAGE_MD5}"

DEFAULT_CFG=$(cat << 'CFGEOF'
FV_SHOW_HIDDEN="0"
FV_FOLDERS_FIRST="1"
FV_REMEMBER="1"
FV_SORT="name"
FV_SORT_DIR="asc"
FV_PERMS_FORMAT="octal"
FV_TEXT_CAP_KB="2048"
FV_MD_RENDER="1"
FV_BTN_COLORS="1"
FV_BTN_LABELS="0"
FV_SPACE="0"
FV_IMG_MAX_MB="50"
FV_ARCHIVE_MAX="1000"
FV_AUTOPLAY="0"
FV_RECYCLE="0"
FV_RECYCLE_DAYS="30"
FV_EDIT_DEFAULT="0"
FV_PALETTE="auto"
FV_NOTIFY="1"
CFGEOF
)

CFG_MISSING=""
for K in $(grep -o "new_cfg\['FV_[A-Z_]*'\]" source/FilesViewerSettings.page | grep -o "FV_[A-Z_]*" | sort -u); do
    grep -q "^${K}=" <<< "$DEFAULT_CFG" || CFG_MISSING="${CFG_MISSING} ${K}"
done
if [[ -n "$CFG_MISSING" ]]; then
    echo "Default config is missing:${CFG_MISSING}"
    exit 1
fi

PLG_DESCRIPTION="A file browser and manager. Previews files and manages daily tasks. Deletes files to a recycle bin per share."

PLG_OLD_PACKAGES='[ -f /var/lib/pkgtools/packages/&name;-&version; ] || exit 0
STAMP=$(date +%Y-%m-%d,%T)
for pkg in /var/lib/pkgtools/packages/&name;-[0-9]*; do
    if [ ! -f "$pkg" ] || [ "${pkg##*/}" = "&name;-&version;" ]; then continue; fi
    mv "$pkg" "$pkg-upgraded-$STAMP" || continue
    removepkg "${pkg##*/}-upgraded-$STAMP" | grep -v "Skipping\.\|Removing files:"
done
for txz in /boot/config/plugins/&name;/&name;-[0-9]*.txz; do
    if [ ! -f "$txz" ] || [ "${txz##*/}" = "&name;-&version;.txz" ]; then continue; fi
    if rm -f "$txz"; then echo "Removed old package ${txz##*/}"; else echo "Could not remove old package ${txz##*/}"; fi
done'

PLG_DEFAULT_CFG='CFG=/boot/config/plugins/&name;/&name;.cfg
if [ ! -f "$CFG" ]; then
    mkdir -p /boot/config/plugins/&name;
    cat > "$CFG.tmp" &lt;&lt; "CFGEOF"
'"${DEFAULT_CFG}"'
CFGEOF
    mv "$CFG.tmp" "$CFG"
fi
exit 0'

PLG_OWN_BIN='fv_own() {
    if [[ -L "$1" || ! -d "$1" ]]; then return 1; fi
    [[ -n "$(find "$1" -mindepth 2 -maxdepth 2 -regextype posix-extended -regex ".*/[0-9]{8}-[0-9]{6}-[a-z0-9]{6}/(meta|event)[.]json" -print -quit 2>/dev/null)" ]]
}'

PLG_INSTALL_SCRIPT='chown root:root /usr /usr/local /usr/local/emhttp /usr/local/emhttp/plugins
chown -R root:root /usr/local/emhttp/plugins/&name;
find /usr/local/emhttp/plugins/&name; -type d -exec chmod 755 {} \;
find /usr/local/emhttp/plugins/&name; -type f -exec chmod 644 {} \;

cp -f /usr/local/emhttp/plugins/&name;/&name;.cron /etc/cron.d/&name;
chmod 644 /etc/cron.d/&name;
if [[ -x /usr/local/sbin/update_cron ]]; then
    /usr/local/sbin/update_cron
fi

SMBX=/boot/config/smb-extra.conf
if ! grep -q "FILESVIEWER RECYCLE BEGIN" "$SMBX" 2>/dev/null; then
    TMPX="$SMBX.fvtmp"
    echo "# FILESVIEWER RECYCLE BEGIN - managed by the files viewer plugin, do not edit" > "$TMPX"
    echo "veto files = /.RecycleBin/" >> "$TMPX"
    echo "# FILESVIEWER RECYCLE END" >> "$TMPX"
    if [[ -f "$SMBX" ]]; then cat "$SMBX" >> "$TMPX"; fi
    mv "$TMPX" "$SMBX"
    smbcontrol all reload-config >/dev/null 2>/dev/null
fi

'"${PLG_OWN_BIN}"'
for FVB in /mnt/*/*/.RecycleBin ; do
    if fv_own "$FVB"; then chown root:root "$FVB" ; chmod 700 "$FVB" ; fi
done

echo ""
echo "----------------------------------------------------"
echo " &name; (&branch; build) installed successfully."
echo " Version : &version;"
echo " Open    : Tools > Viewers Suite > Files Viewer"
echo " Settings: Settings > Files Viewer Settings"
echo "----------------------------------------------------"
echo ""'

PLG_REMOVE_SCRIPT='rm -f /etc/cron.d/&name;
if [[ -x /usr/local/sbin/update_cron ]]; then
    /usr/local/sbin/update_cron
fi

'"${PLG_OWN_BIN}"'
FVBINS=()
for FVB in /mnt/*/*/.RecycleBin ; do
    if fv_own "$FVB"; then FVBINS+=("$FVB") ; fi
done

sed -i "/FILESVIEWER RECYCLE BEGIN/,/FILESVIEWER RECYCLE END/d" /boot/config/smb-extra.conf 2>/dev/null
smbcontrol all reload-config >/dev/null 2>/dev/null

for pkg in /var/lib/pkgtools/packages/&name;-[0-9]*; do
    if [ -f "$pkg" ]; then removepkg "${pkg##*/}"; fi
done
rm -rf /usr/local/emhttp/plugins/&name;
rm -rf /tmp/&name;
rm -f /var/log/&name;.log /var/log/&name;.log.1

rm -f /boot/config/plugins/&name;/&name;-*.txz /boot/config/plugins/&name;/&name;-*.txz.b64 /boot/config/plugins/&name;/&name;.cfg.bak
rmdir /boot/config/plugins/&name; 2>/dev/null

echo ""
echo "----------------------------------------------------"
echo " &name; has been removed."
echo ""
echo " Your settings were left in place:"
echo "   /boot/config/plugins/&name;/&name;.cfg"
if (( ${#FVBINS[@]} )); then
    echo ""
    echo " The recycle bins were left as they are, with everything"
    echo " still in them, and a reinstall picks them up. Delete these"
    echo " folders if you want them gone for good:"
    for FVB in "${FVBINS[@]}"; do echo "   $FVB" ; done
fi
echo "----------------------------------------------------"
echo ""'

echo "Generating ${PLUGIN_NAME}.plg (${BRANCH} target)..."

if [[ "$LOCAL_INSTALL" == "local" ]]; then
    PACKAGE_TYPE=' Type="base64"'
    PACKAGE_SOURCE="<INLINE>$(base64 < "${PACKAGE_PATH}" | tr -d '\r\n')</INLINE>"
else
    PACKAGE_TYPE=''
    PACKAGE_SOURCE='<URL>&pluginURL;</URL>'
fi

cat > "${PLUGIN_NAME}.plg" << EOF
<?xml version='1.0' standalone='yes'?>
<!DOCTYPE PLUGIN [
 <!ENTITY name      "${PLUGIN_NAME}">
 <!ENTITY author    "${AUTHOR}">
 <!ENTITY version   "${VERSION}">
 <!ENTITY branch    "${BRANCH}">
 <!ENTITY gitURL    "${GIT_URL}">
 <!ENTITY pluginURL "${PLUGIN_URL_STRUCTURE}">
 <!ENTITY selfURL   "${RAW_URL}/&branch;/&name;.plg">
 <!ENTITY md5       "${PACKAGE_MD5}">
 <!ENTITY launch    "Settings/FilesViewerSettings">
]>

<PLUGIN name="&name;" Title="Files Viewer" author="&author;" version="&version;"
        pluginURL="&selfURL;" launch="&launch;"
        icon="img/filesviewerplugin.png"
        min="7.2.0"
        support="${GIT_URL}/issues">

<DESCRIPTION>
<![CDATA[
${PLG_DESCRIPTION}
]]>
</DESCRIPTION>

<CHANGES>
<![CDATA[
${CHANGES_BLOCK}
]]>
</CHANGES>

<FILE Name="/boot/config/plugins/&name;/&name;-&version;.txz"${PACKAGE_TYPE} Run="upgradepkg --reinstall --install-new">
  ${PACKAGE_SOURCE}
  <MD5>&md5;</MD5>
</FILE>

<FILE Run="/bin/bash">
<INLINE>
${PLG_OLD_PACKAGES}
</INLINE>
</FILE>

<FILE Run="/bin/bash">
<INLINE>
${PLG_DEFAULT_CFG}
</INLINE>
</FILE>

<FILE Run="/bin/bash">
<INLINE>
${PLG_INSTALL_SCRIPT}
</INLINE>
</FILE>

<FILE Run="/bin/bash" Method="remove">
<INLINE>
${PLG_REMOVE_SCRIPT}
</INLINE>
</FILE>

</PLUGIN>
EOF

rm -rf "${PACKAGE_DIR_TEMP}"

if command -v xmllint > /dev/null; then
    xmllint --noout "${PLUGIN_NAME}.plg"
fi

echo ""
echo "Build complete!"
echo "   Package : ${PACKAGE_PATH}  ($(du -h "${PACKAGE_PATH}" | cut -f1))"
echo "   PLG     : ${PLUGIN_NAME}.plg"
echo "   MD5     : ${PACKAGE_MD5}"
echo "   Version : ${VERSION}"
echo "   Branch  : ${BRANCH}"
echo ""
