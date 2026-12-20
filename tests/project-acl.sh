#!/bin/bash
# Linux only. Run as root with a non-root test account and a trusted script.
set -euo pipefail
user=${1:?OS account}
script=${2:-"$(realpath "$(dirname "$0")/../bin/agent/permissions.py")"}
test "$(id -u)" = 0
test "$(id -u "$user")" != 0
temp=$(mktemp -d)
trap 'rm -rf -- "$temp"' EXIT
chmod 711 "$temp"
project="$temp/web"
mkdir -p "$project/vendor/test/pkg" "$project/node_modules"
chown "$user" "$project"
touch "$project/yii" "$project/composer.json" "$project/composer.lock" "$temp/control"
ln -s "$temp/control" "$project/vendor/skip"
file="$project/vendor/test/pkg/file"
touch "$file"
setfacl -m "u:$user:rwx,g::r-x,m::r--" "$file"
for pass in 1 2; do
    result=$(python3 -I "$script" "$user" "$project")
    backup=$(printf '%s\n' "$result" | head -1 | cut -d' ' -f2)
    [[ "$backup" =~ ^/root/dashboard-acl-[a-zA-Z0-9_-]+$ ]]
    test -s "$backup/before.acl"
    runuser -u "$user" -- test -w "$file"
    runuser -u "$user" -- test -w "$project/composer.lock"
    runuser -u "$user" -- test ! -w "$temp/control"
    getfacl -cp "$file" | grep -Fxq 'group::r--'
    touch "$project/vendor/test/pkg/new"
    runuser -u "$user" -- test -w "$project/vendor/test/pkg/new"
    if [ "$pass" = 1 ]; then first=$backup; fi
done
setfacl -P --restore="$first/before.acl"
runuser -u "$user" -- test ! -w "$file"
rm -- "$first/before.acl" "$backup/before.acl"
rmdir "$first" "$backup"
echo "ACL OK"

# Simulate a shared web group and deployment with a restrictive umask.
reader=${3:-www-data}
group=$(id -gn "$reader")
test "$group" != "$(id -gn "$user")"
mkdir -p "$project/assets/vue" "$project/www/vue/dist"
chown "$user:$group" "$project"
chmod 750 "$project"
chown "$user" "$project/assets/vue" "$project/www/vue"
chmod 755 "$project/assets" "$project/assets/vue" "$project/www" "$project/www/vue"
secret="$project/vendor/.env"
touch "$secret"
chmod 600 "$secret"
chmod 700 "$project/vendor/test/pkg"
setfacl -m "g:$group:rwx,m::---" "$project/vendor/test/pkg"
original=$(stat -c '%g:%a' "$project/vendor/test/pkg")
cd "$project"
for pass in 1 2; do
    result=$(python3 -I "$script" "$user" "$project")
    backup=$(printf '%s\n' "$result" | head -1 | cut -d' ' -f2)
    [[ "$backup" =~ ^/root/dashboard-acl-[a-zA-Z0-9_-]+$ ]]
    if [ "$pass" = 1 ]; then first=$backup; fi
    for path in vendor/test/pkg assets/vue/dist www/vue/dist; do
        runuser -u "$user" -- sh -c 'umask 077; mkdir "$1"; touch "$1/example"' sh "$path/child$pass"
        test "$(stat -c %G "$path/child$pass/example")" = "$group"
        runuser -u "$reader" -- test -r "$path/child$pass/example"
        runuser -u "$reader" -- test ! -w "$path/child$pass/example"
        runuser -u "$reader" -- test ! -w "$path/child$pass"
    done
    runuser -u "$reader" -- test ! -r "$secret"
    # Keep the web group readable even if a deployment clears the setgid bit.
    runuser -u "$user" -- chmod g-s assets/vue/dist
    runuser -u "$user" -- sh -c 'umask 077; mkdir "$1"; touch "$1/example"' sh "assets/vue/dist/plain$pass"
    preflight() {
        runuser -u "$user" -- python3 -I "$script" --preflight composer build
    }
    test -z "$(preflight)"
    chmod g-rx assets/vue/dist
    test "$(preflight)" = "read assets/vue/dist"
    chmod g+rx assets/vue/dist
    setfacl -m d:m::--- assets/vue/dist
    test "$(preflight)" = "inherit assets/vue/dist"
    setfacl -m "d:m::r-x,d:g:$group:---" assets/vue/dist
    test "$(preflight)" = "inherit assets/vue/dist"
    setfacl -m "d:g:$group:r-x" assets/vue/dist
    test -z "$(preflight)"
    probe="assets/vue/dist/plain$pass/example"
    test "$(stat -c %G "$probe")" != "$group"
    runuser -u "$reader" -- test -r "$probe"
    runuser -u "$reader" -- test ! -w "$probe"
    runuser -u "$reader" -- test ! -w "assets/vue/dist/plain$pass"
    runuser -u "$user" -- python3 -I "$script" --check composer
    runuser -u "$user" -- python3 -I "$script" --check build
    runuser -u "$user" -- php -r '
        require dirname($argv[1]) . "/SiteWorkflow.php";
        umask(0077);
        $runner = new ReflectionMethod(SiteWorkflow::class, "runStep");
        $runner->setAccessible(true);
        $runner->invoke(new SiteWorkflow([]), "composer", [PHP_BINARY, "-r", "exit(umask() === 0027 ? 0 : 1);"], ["vendor"]);
        if (umask() !== 0077) throw new Exception("Leaked deployment umask");
    ' "$script"
    chmod 600 vendor/test/pkg/child1/example
    if runuser -u "$user" -- python3 -I "$script" --check composer; then
        echo 'Missed restricted ACL mask' >&2
        exit 1
    fi
done
setfacl -P --restore="$first/before.acl"
test "$(stat -c '%g:%a' "$project/vendor/test/pkg")" = "$original"
rm -- "$first/before.acl" "$backup/before.acl"
rmdir "$first" "$backup"
echo "Shared group ACL OK"
