#!/usr/bin/env bash
# Chooza AI-Ready Catalog (OSL-3.0).
#
# CI only: the 7 known llms.txt modules, each installed for real from Packagist into the CI
# store (never a real store), and our llms.txt setting tried against each. Run from the
# Magento root, after llms.sh:
#
#   bash <module>/Test/Ci/llms-modules.sh <site-url> <table-file> <mysql-args...>
#
# Per module:
#   installed  composer require of the exact version our detection was written against, then
#              setup:upgrade; its module name is the one we look for.
#   setting    each setting we read exists in its own admin settings (system.xml), so the
#              test turns its llms.txt on and off the way its admin would.
#   off        its llms.txt setting off: ours turns on and answers /llms.txt.
#   on         its llms.txt setting on: ours stays off, and the message names the module.
# Plus a physical pub/llms.txt (no module): ours stays off.
#
# Writes a Markdown table to <table-file> (and the job summary). Exits 1 if any case fails.
set -uo pipefail
site="${1%/}"
table="$2"
shift 2
mysql_args=("$@")
failures=0
php_version=$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')
magento_version=$(bin/magento --version | grep -oE '[0-9]+\.[0-9]+\.[0-9]+(-p[0-9]+)?' | head -1)

# package | version | module name | label in our message | settings that turn its llms.txt on |
# settings that must be off for it to serve (from Model/LlmsTxt/KnownModules.php).
MODULES=(
  "mage-os/module-llm-txt|0.2.2|MageOS_LlmTxt|Mage-OS llms.txt|llmtxt/general/enabled|"
  "angeo/module-llms-txt|5.2.0|Angeo_LlmsTxt|Angeo LlmsTxt|angeo_llms/general/enabled,angeo_llms/formats/generate_llms_txt|angeo_llms/general/exclude_store"
  "rkd/module-llms-txt|1.0.0|RKD_LlmsTxt|RKD LLMs.txt|rkd_llmstxt/general/enabled|"
  "yu-dev/module-llms-txt|v1.0.1|Yu_LlmsTxt|Yu LlmsTxt|yu_llmstxt/general/enabled|"
  "mage2kishan/module-llms-txt|1.5.8|Panth_LlmsTxt|Panth LLMs.txt|panth_llms_txt/llms_txt/enabled|"
  "get-crawly/magento2-crawly|1.1.0|Limely_Crawly|Crawly|limely_crawly/llmstxt/enabled|"
  "epuzzle/magento2-module-llmstxt|1.0.0|EPuzzle_LLMsTxt|ePuzzle LLMs.txt|epuzzle_llmstxt/general/is_on|"
)

sql() { mysql "${mysql_args[@]}" -N -e "$1"; }
set_config() {
  local path value
  for path in ${1//,/ }; do
    sql "INSERT INTO core_config_data (scope, scope_id, path, value) VALUES ('default', 0, '$path', '$2') ON DUPLICATE KEY UPDATE value = '$2';"
  done
}
flush() { bin/magento cache:clean config full_page > /dev/null 2>&1; }
ours_on() { bin/magento config:set chooza_arc/llms/enabled 1 2>&1; }
ours_off() { bin/magento config:set chooza_arc/llms/enabled 0 > /dev/null 2>&1; }
ours_value() { sql "SELECT COALESCE(MAX(value), 0) FROM core_config_data WHERE path = 'chooza_arc/llms/enabled' AND scope = 'default'"; }
fetch() { curl -s -o /tmp/llms-body -D /tmp/llms-headers -w '%{http_code}' "$site/llms.txt"; }
is_ours() { grep -qi '^x-chooza-llms: 1' /tmp/llms-headers; }
answered() {
  local code
  code=$(fetch)
  if [ "$code" != 200 ]; then echo "HTTP $code"; elif is_ours; then echo "ours (200)"; else echo "theirs (200)"; fi
}
# Every section/group/field id in the package's admin settings, as "section/group/field" paths.
settings_of() {
  php -r '
    $paths = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($argv[1], FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!preg_match("#etc/adminhtml/.*\.xml$#", str_replace("\\\\", "/", (string) $f))) continue;
        $x = @simplexml_load_file((string) $f);
        if (!$x) continue;
        foreach ($x->xpath("//section") as $s) foreach ($s->xpath(".//group") as $g) foreach ($g->xpath("./field") as $fl)
            $paths[] = $s["id"] . "/" . $g["id"] . "/" . $fl["id"];
        // Settings split into included files: groups and fields without their section.
        foreach ($x->xpath("/include/group") as $g) foreach ($g->xpath("./field") as $fl)
            $paths[] = "*/" . $g["id"] . "/" . $fl["id"];
    }
    echo implode("\n", array_unique($paths));
  ' "$1"
}
has_setting() {
  local list="$1" path="$2"
  printf '%s\n' "$list" | grep -qxF "$path" || printf '%s\n' "$list" | grep -qxF "*/${path#*/}"
}

{
  echo "### Known llms.txt modules: Magento $magento_version, PHP $php_version"
  echo
  echo "| Module (version) | Installed | Its settings found | Its llms.txt off: ours | Its llms.txt on: ours | /llms.txt with theirs on |"
  echo "|---|---|---|---|---|---|"
} > "$table"
row() { echo "| $* |" >> "$table"; }

ours_off
for spec in "${MODULES[@]}"; do
  IFS='|' read -r package version module label on off <<< "$spec"
  name="$label ($package $version)"
  echo "=== $name"
  note=""
  if ! composer require --no-interaction --no-progress "$package:$version" > /tmp/composer.log 2>&1; then
    # A module that declares an older PHP than this job's: installed anyway to test detection
    # (this is a throwaway CI store), and said so in the table.
    if grep -qiE 'requires php|php version' /tmp/composer.log \
      && composer require --no-interaction --no-progress --ignore-platform-req=php "$package:$version" > /tmp/composer.log 2>&1; then
      note=" (declares no support for PHP $php_version; installed anyway for this test)"
    elif needs=$(grep -oE 'requires magento/[a-z-]+ [^ ]+' /tmp/composer.log | head -1) && [ -n "$needs" ]; then
      # Made for newer Magento only: a store on this version can't have it, so nothing to detect.
      echo "n/a  $name: not installable on Magento $magento_version ($needs)"
      row "$name | not installable on Magento $magento_version (it $needs) | – | – | – | –"
      continue
    else
      echo "FAIL $name: composer require"
      tail -20 /tmp/composer.log
      row "$name | **no**: composer require failed | – | – | – | –"
      failures=$((failures + 1))
      continue
    fi
  fi
  if ! bin/magento setup:upgrade --no-interaction > /tmp/upgrade.log 2>&1; then
    echo "FAIL $name: setup:upgrade"
    tail -30 /tmp/upgrade.log
    row "$name | **no**: setup:upgrade failed | – | – | – | –"
    failures=$((failures + 1))
    composer remove --no-interaction "$package" > /dev/null 2>&1
    bin/magento setup:upgrade --no-interaction > /dev/null 2>&1
    continue
  fi
  status=$(bin/magento module:status "$module" 2>&1 | tail -1)
  if ! echo "$status" | grep -qi 'enabled'; then
    echo "FAIL $name: module $module is not there ($status)"
    row "$name | **no**: no module named $module | – | – | – | –"
    failures=$((failures + 1))
    continue
  fi
  installed="yes, $module$note"

  # Each setting we read exists in the module's own admin settings.
  dir=$(composer show --path "$package" 2>/dev/null | awk '{print $2}')
  list=$(settings_of "$dir")
  missing=""
  for path in ${on//,/ } ${off//,/ }; do
    has_setting "$list" "$path" || missing="$missing $path"
  done
  if [ -z "$missing" ]; then settings="yes"; else settings="**no**:$missing"; failures=$((failures + 1)); echo "FAIL $name: settings not in its system.xml:$missing"; fi

  # Its llms.txt off: ours turns on and answers.
  set_config "$on" 0
  [ -n "$off" ] && set_config "$off" 0
  flush
  out=$(ours_on)
  served=$(answered)
  if [ "$(ours_value)" = 1 ] && [ "$served" = "ours (200)" ]; then
    case_off="allowed, answers"
    echo "ok   $name: its llms.txt off, ours turns on and answers"
  else
    case_off="**refused**: $(echo "$out" | tr '\n' ' ' | cut -c1-120)"
    failures=$((failures + 1))
    echo "FAIL $name: its llms.txt off, ours: $out / $served"
  fi
  ours_off

  # Its llms.txt on: ours stays off, and says which module.
  set_config "$on" 1
  flush
  out=$(ours_on)
  if [ "$(ours_value)" = 0 ] && echo "$out" | grep -qF "$label already serves llms.txt"; then
    case_on="refused, names it"
    echo "ok   $name: its llms.txt on, ours refused: $(echo "$out" | tail -1 | cut -c1-200)"
  else
    case_on="**not refused**: $(echo "$out" | tr '\n' ' ' | cut -c1-120)"
    failures=$((failures + 1))
    echo "FAIL $name: its llms.txt on, ours: $out"
  fi
  theirs=$(answered)
  ours_off
  # Back off, so the next module's cases start clean.
  set_config "$on" 0
  flush
  row "$name | $installed | $settings | $case_off | $case_on | $theirs"
done

# A physical pub/llms.txt (no module needed): ours stays off; the file answers.
printf '# A file someone uploaded\n' > pub/llms.txt
out=$(ours_on)
served=$(answered)
if [ "$(ours_value)" = 0 ] && echo "$out" | grep -q 'llms.txt file already exists' && [ "$served" = "theirs (200)" ]; then
  row "A physical pub/llms.txt | – | – | – | refused, names the file | the file (200)"
  echo "ok   physical pub/llms.txt: refused"
else
  row "A physical pub/llms.txt | – | – | – | **not refused** | $served"
  failures=$((failures + 1))
  echo "FAIL physical pub/llms.txt: $out / $served"
fi
rm -f pub/llms.txt
ours_off

# Remove the modules again, so the store is as before (the uninstall check runs next).
packages=()
for spec in "${MODULES[@]}"; do
  IFS='|' read -r package _ <<< "$spec"
  composer show "$package" > /dev/null 2>&1 && packages+=("$package")
done
if [ ${#packages[@]} -gt 0 ]; then
  if composer remove --no-interaction --no-progress --ignore-platform-req=php "${packages[@]}" > /tmp/composer.log 2>&1     && bin/magento setup:upgrade --no-interaction > /tmp/upgrade.log 2>&1; then
    echo "ok   removed again: ${packages[*]}"
  else
    echo "FAIL could not remove the modules again"
    tail -20 /tmp/composer.log /tmp/upgrade.log
    failures=$((failures + 1))
  fi
fi

echo >> "$table"
cat "$table"
[ -n "${GITHUB_STEP_SUMMARY:-}" ] && cat "$table" >> "$GITHUB_STEP_SUMMARY"
echo "Known llms.txt modules: $failures failed"
exit $((failures > 0 ? 1 : 0))
