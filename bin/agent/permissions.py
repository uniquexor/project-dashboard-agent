#!/usr/bin/python3 -I
"""Offline root ACL setup, unprivileged Git access repair and deployment checks."""
import os
import pwd
import re
import shutil
import stat
import subprocess
import sys
import tempfile
from collections import defaultdict

os.umask(0o077)
os.environ.clear()
os.environ['PATH'] = '/usr/sbin:/usr/bin:/sbin:/bin'

outputs = {'composer': ('vendor',), 'build': ('assets/vue/dist', 'www/vue/dist')}
shared = set(outputs['composer'] + outputs['build'])


def project_group():
    info = os.stat('.')
    if not info.st_gid or info.st_gid == pwd.getpwuid(info.st_uid).pw_gid:
        return None
    acl = subprocess.check_output(['getfacl', '-cne', '.'])
    entry = next(line for line in acl.splitlines() if line.startswith(b'group::'))
    access = entry.split(b'#effective:')[-1].split(b'::')[-1].strip()
    return info.st_gid if access[0:1] == b'r' and access[2:3] == b'x' else None


def fail(error):
    raise error


def check_group(paths, gid):
    # Check the effective ACL, not just stat's group bits (the ACL mask).
    data = subprocess.check_output(['getfacl', '-ne', '--', *paths])
    records = data.rstrip().split(b'\n\n')
    if len(records) != len(paths):
        sys.exit('Incomplete ACL listing')
    for (path, directory), record in zip(paths.items(), records):
        group = int(re.search(br'^# group: (\d+)$', record, re.M)[1])
        permissions = set()
        matched = False
        for line in record.splitlines():
            if (line.startswith(b'group::') and group == gid) or line.startswith(b'group:%d:' % gid):
                matched = True
                permissions.update(line.split(b'#effective:')[-1].split(b':')[-1].strip())
            elif line.startswith(b'other::') and not matched:
                permissions.update(line.split(b'::')[-1])
        if not permissions.issuperset(b'rx' if directory else b'r'):
            sys.exit('Missing project group read access: ' + repr(path))
    paths.clear()


def preflight(steps):
    gid = project_group()
    if gid is None:
        return
    for step in steps:
        trees = outputs[step]
        if step == 'build':
            # Alternative layouts need not both have a dist directory.
            trees = [tree for tree in trees if os.path.lexists(tree)] or trees
        for tree in trees:
            parent = os.path.dirname(tree)
            if parent and not os.path.isdir(parent):
                continue
            if os.path.realpath(tree) != os.path.abspath(tree) or not os.path.isdir(tree):
                return 'directory ' + tree
            info = os.stat(tree)
            inherits_group = info.st_gid == gid and info.st_mode & stat.S_ISGID
            acl = subprocess.check_output(['getfacl', '-cne', '--', tree]).splitlines()
            for prefix in (b'', b'default:'):
                # With no default ACL, runStep uses umask 0027 on setgid outputs.
                if prefix and not any(line.startswith(prefix) for line in acl):
                    if not inherits_group:
                        return 'inherit ' + tree
                    continue
                owning = inherits_group if prefix else info.st_gid == gid
                rights = set()
                for line in acl:
                    if line.startswith(prefix + b'group:%d:' % gid) or (owning and line.startswith(prefix + b'group::')):
                        rights.update(line.split(b'#effective:')[-1].split(b':')[-1].strip())
                if not rights.issuperset(b'rx'):
                    return ('inherit ' if prefix else 'read ') + tree


def verify(step):
    gid = project_group()
    if gid is None:
        return
    paths = {}
    for tree in outputs[step]:
        if not os.path.exists(tree) and step == 'build':
            continue
        if os.path.realpath(tree) != os.path.join(os.getcwd(), tree) or not os.path.isdir(tree):
            sys.exit('Expected a local directory: ' + tree)
        for folder, dirs, files in os.walk(tree, onerror=fail):
            for name in ['.'] + files:
                path = folder if name == '.' else os.path.join(folder, name)
                if name == '.env' or name.startswith('.env.') or os.path.islink(path):
                    continue
                paths[path] = name == '.'
                if len(paths) >= 200:
                    check_group(paths, gid)
    if paths:
        check_group(paths, gid)


def application_file(path):
    parts = path.lower().split('/')
    if any(not p or p.startswith('.') or p in ('private', 'secrets', 'keys', 'runtime', 'storage',
                                                'node_modules', 'vendor', 'backups') for p in parts):
        return False
    name = parts[-1]
    if re.search(r'(^|[._-])(secrets?|passwords?|credentials|private|local|tokens?)([._-]|$)', name):
        return False
    return (path in ('composer.json', 'composer.lock', 'package.json', 'package-lock.json',
                     'npm-shrinkwrap.json', 'yii', 'bin/inventory/install.sh', 'bin/inventory/install.ps1')
            or name.endswith(('.php', '.phtml', '.inc', '.twig', '.html', '.css', '.js', '.mjs', '.vue',
                              '.svg', '.png', '.jpg', '.jpeg', '.gif', '.webp', '.ico', '.woff', '.woff2')))


def grant_read(fd, gid, directory):
    # Work on pinned inodes, never a path that could have been replaced by a symlink.
    info = os.fstat(fd)
    needed = 5 if directory else 4
    current = (info.st_mode >> 3) & 7
    has_acl = 'system.posix_acl_access' in os.listxattr(fd)
    if not has_acl:
        if info.st_gid == gid:
            if current & needed != needed:
                os.fchmod(fd, stat.S_IMODE(info.st_mode) | (needed << 3))
            return
        if info.st_mode & needed == needed:
            return
    target = '/proc/self/fd/%d' % fd
    acl = subprocess.check_output(['getfacl', '-cpne', '--', target], pass_fds=(fd,)) if has_acl else b''
    entry = b'group::' if info.st_gid == gid else b'group:%d:' % gid
    existing = 0
    for line in acl.splitlines():
        if line.startswith(entry):
            rights = line.split(b'#effective:')[-1].split(b':')[-1].strip()
            existing = sum(bit for bit, char in zip((4, 2, 1), b'rwx') if char in rights)
    if existing & needed == needed:
        return
    # Expanding an ACL mask must not activate unrelated, deliberately masked rights.
    if has_acl and current & needed != needed:
        for line in acl.splitlines():
            if line.startswith((b'default:', entry)) or b'#effective:' not in line:
                continue
            raw = line.split(b'#')[0].strip().split(b':')[-1]
            if any(needed & ~current & bit and char in raw for bit, char in zip((4, 2, 1), b'rwx')):
                sys.exit('Review restricted ACL mask before granting project read access')

    def fmt(bits):
        return ''.join(c if bits & b else '-' for c, b in zip('rwx', (4, 2, 1)))

    rule = entry.decode() + fmt(existing | needed) + ',mask::' + fmt(current | needed)
    subprocess.check_call(['setfacl', '-n', '-m', rule, '--', target], pass_fds=(fd,))


def git_access(before, after, locks):
    gid = project_group()
    if gid is None:
        return
    changes = subprocess.check_output(['git', 'diff', '--raw', '-z', '--no-renames', '--no-ext-diff',
                                       '--no-textconv', '--diff-filter=AMT', before, after, '--']).split(b'\0')
    files = set(locks)
    for meta, name in zip(changes[::2], changes[1::2]):
        if meta.split()[1] in (b'100644', b'100755'):
            files.add(os.fsdecode(name))
    verified = {}
    device = os.stat('.').st_dev
    for path in sorted(files):
        if not application_file(path):
            continue
        parent = os.open('.', os.O_RDONLY | os.O_DIRECTORY)
        try:
            prefix = ''
            parts = path.split('/')
            for index, name in enumerate(parts):
                directory = index < len(parts) - 1
                prefix = os.path.join(prefix, name)
                flags = os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK
                child = os.open(name, flags | (os.O_DIRECTORY if directory else 0), dir_fd=parent)
                os.close(parent)
                parent = child
                info = os.fstat(child)
                if info.st_dev != device or (not directory and (not stat.S_ISREG(info.st_mode)
                        or info.st_nlink != 1 or info.st_mode & 0o6000 or info.st_uid != os.geteuid())):
                    sys.exit('Unexpected Git output')
                if prefix not in verified:
                    grant_read(child, gid, directory)
                    verified[prefix] = directory
        finally:
            os.close(parent)
    paths = list(verified)
    for start in range(0, len(paths), 200):
        check_group({path: verified[path] for path in paths[start:start + 200]}, gid)


if len(sys.argv) >= 4 and sys.argv[1] == '--git':
    if (not os.geteuid() or not all(re.fullmatch('[a-f0-9]{40}([a-f0-9]{24})?', rev) for rev in sys.argv[2:4])
            or not set(sys.argv[4:]) <= {'composer.lock', 'package-lock.json'}):
        sys.exit('Expected project account, two Git revisions and optional lock files')
    git_access(sys.argv[2], sys.argv[3], sys.argv[4:])
    sys.exit(0)


if len(sys.argv) >= 3 and sys.argv[1] == '--preflight' and set(sys.argv[2:]) <= outputs.keys():
    if not os.geteuid():
        sys.exit('Run deployment checks as the project account')
    print(preflight(sys.argv[2:]) or '')
    sys.exit(0)

if len(sys.argv) == 3 and sys.argv[1] == '--check' and sys.argv[2] in outputs:
    if not os.geteuid():
        sys.exit('Run deployment checks as the project account')
    verify(sys.argv[2])
    sys.exit(0)

if os.geteuid() or len(sys.argv) != 3:
    sys.exit('Usage as root: python3 -I permissions.py USER PROJECT')
user, root = sys.argv[1:]
if not re.fullmatch('[a-z_][a-z0-9_-]{0,63}', user) or not re.fullmatch('/[a-zA-Z0-9_@. /-]+', root):
    sys.exit('Invalid account or path')
uid = pwd.getpwnam(user).pw_uid
if not uid or os.path.realpath(root) != root or os.stat(root).st_uid != uid:
    sys.exit('Use the canonical project path owned by the non-root deployment account')
if not shutil.which('setfacl') or not shutil.which('getfacl'):
    sys.exit('Install Linux acl tools first')
os.chdir(root)
if os.getcwd() != root or os.stat('.').st_uid != uid:
    sys.exit('Project changed during repair')
device = os.stat('.').st_dev
gid = project_group()
if not os.path.isfile('yii') or not os.path.isfile('composer.json'):
    sys.exit('Expected a Yii project')
trees = shared | {'node_modules', '.git'}
parents = {'.', 'assets', 'assets/vue', 'www', 'www/vue'}
if os.path.isdir('.git'):
    # Do not execute Git with administrator privileges in the project.
    tracked = subprocess.check_output(['runuser', '-u', user, '--', 'git', 'ls-files', '-z'])
    for item in tracked.split(b'\0'):
        path = os.path.dirname(os.fsdecode(item))
        while path and path not in parents:
            parents.add(path)
            path = os.path.dirname(path)

backup = tempfile.mkdtemp(prefix='dashboard-acl-', dir='/root')
print(root, backup, flush=True)
print('Project read group ID:', gid if gid is not None else 'not detected, deployment ACL only', flush=True)
if gid is not None:
    for tree in sorted(shared):
        parent = os.path.dirname(tree) or '.'
        if os.path.isdir(parent) and not os.path.lexists(tree):
            if os.path.realpath(parent) != os.path.abspath(parent):
                sys.exit('Review linked parent: ' + parent)
            subprocess.check_call(['runuser', '-u', user, '--', 'mkdir', '--', tree])
pending = {}
count = 0


def flush():
    global count
    if not pending:
        return
    files = ['/proc/self/fd/%d' % fd for fd in pending]
    records = subprocess.check_output(['getfacl', '-np', '--', *files], pass_fds=tuple(pending))
    groups = defaultdict(list)
    group_changes = []
    for record in records.rstrip().split(b'\n\n'):
        head, body = record.split(b'\n', 1)
        fd = int(head.rsplit(b'/', 1)[1])
        path, directory, inherit, readable = pending[fd]
        named = b'group:%d:' % gid if readable else None
        # Never widen a masked ACL for a different principal.
        preserve = ''
        for line in body.splitlines():
            if b'#effective:' in line and not line.startswith((b'user:%d:' % uid, b'default:user:%d:' % uid)):
                if readable and line.startswith((b'group::', b'default:group::', named, b'default:' + named)):
                    continue
                if line.startswith(b'group::'):
                    preserve = ',g::' + line.split(b'#effective:')[1].decode('ascii')
                else:
                    sys.exit('Review existing masked ACL: ' + path)
        perms = 'rwx' if directory or os.fstat(fd).st_mode & 0o111 else 'rw-'
        rule = 'u:%d:%s' % (uid, perms) if os.fstat(fd).st_uid != uid else 'u::' + perms
        rule += preserve
        if readable:
            access = 'r-x' if directory or os.fstat(fd).st_mode & 0o100 else 'r--'
            rule += ',g::' + access
            if b'\n' + named in body:
                rule += ',g:%d:%s' % (gid, access)
            group_changes.append((fd, directory))
        if inherit:
            rule += ',d:u:%d:rwx' % uid
            if b'default:' not in body:
                rule += ',d:u::rwx,d:o::---'
                if not readable:
                    rule += ',d:g::---'
            if readable:
                # The owning group can change if a deployment clears setgid.
                rule += ',d:g::r-x,d:g:%d:r-x' % gid
        groups[rule].append(fd)
        log.write(b'# file: ' + os.fsencode(root + '/' + path) + b'\n' + body + b'\n\n')
    log.flush()
    for fd, directory in group_changes:
        info = os.fstat(fd)
        if info.st_gid != gid:
            os.fchown(fd, -1, gid)
        if directory:
            os.fchmod(fd, stat.S_IMODE(info.st_mode) | stat.S_ISGID)
    for rule, fds in groups.items():
        subprocess.check_call(['setfacl', '-m', rule, '--', *['/proc/self/fd/%d' % fd for fd in fds]],
                              pass_fds=tuple(fds))
        count += len(fds)
    for fd in pending:
        os.close(fd)
    pending.clear()


def collect(parent, name, path, directory, inherit=False, readable=False):
    info = os.stat(name, dir_fd=parent, follow_symlinks=False)
    if stat.S_ISLNK(info.st_mode):
        return
    if info.st_dev != device or info.st_uid not in (0, uid) or '\n' in path or '\r' in path or '\\' in path:
        sys.exit('Review owner, mount or path: ' + path)
    if not directory:
        if not stat.S_ISREG(info.st_mode) or info.st_mode & 0o6000:
            sys.exit('Review special file: ' + path)
        if info.st_nlink > 1:
            # npm hardlinks executables. Writable parent directories suffice for replacement.
            return
    if not readable and info.st_uid == uid and not inherit and info.st_mode & 0o600 == 0o600 and (not directory or info.st_mode & 0o100):
        return
    fd = os.open(name, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK, dir_fd=parent)
    if not os.path.samestat(info, os.fstat(fd)):
        sys.exit('Project changed during repair')
    pending[fd] = path, directory, inherit, readable
    if len(pending) >= 200:
        flush()


with open(backup + '/before.acl', 'xb') as log:
    for folder, dirs, files, parent in os.fwalk('.', onerror=fail, follow_symlinks=False):
        path = os.path.normpath(folder)
        tree = next((t for t in trees if path == t or path.startswith(t + '/')), None)
        if path == '.git/hooks' or path.startswith('.git/hooks/'):
            dirs.clear()
            continue
        if not tree:
            dirs[:] = [d for d in dirs if os.path.normpath(folder + '/' + d) in parents | trees]
        readable = gid is not None and tree in shared
        collect(parent, '.', path, True, readable or tree in ('vendor', 'node_modules', '.git'), readable)
        for name in files:
            if tree == '.git' and not (path.startswith('.git/logs') or name == 'FETCH_HEAD'):
                continue
            if name == '.env' or name.startswith('.env.'):
                continue
            if tree or (path == '.' and name in ('composer.lock', 'package-lock.json')):
                collect(parent, name, os.path.normpath(folder + '/' + name), False, readable=readable)
    flush()
print('Updated ACL:', count)
