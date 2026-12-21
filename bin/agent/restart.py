"""Single request from a systemd Accept=yes UNIX socket. Run with python3 -I."""
import http.client
import json
import os
from pathlib import Path
import pwd
import re
import socket
import stat
import struct
import subprocess
from urllib.parse import urlsplit


def require(condition):
    if not condition:
        raise ValueError("policy")


def trusted(path):
    path = Path(path)
    require(path.is_absolute() and ".." not in path.parts)
    for entry in (path, *path.parents):
        info = entry.lstat()
        require(info.st_uid == 0 and not info.st_mode & 0o022 and not stat.S_ISLNK(info.st_mode))
    require(path.is_file())


def systemctl(*args):
    return subprocess.check_output(
        ["/usr/bin/systemctl", "--system", "--no-pager", "--no-ask-password", *args],
        env={"PATH": "/usr/sbin:/usr/bin", "LC_ALL": "C"}, timeout=100, universal_newlines=True
    ).strip()


def validate_unit(name, path, uid):
    require(re.fullmatch(r"[a-zA-Z0-9][a-zA-Z0-9_.-]{0,118}\.service", name))
    require(uid != 0 and os.path.realpath(path) == path and os.path.isdir(path) and os.stat(path).st_uid == uid)
    fields = "Id,LoadState,User,WorkingDirectory,FragmentPath,DropInPaths,NeedDaemonReload,RootDirectory,RootImage"
    data = dict(line.split("=", 1) for line in systemctl("show", "--property=" + fields, name).splitlines())
    require(data["Id"] == name and data["LoadState"] == "loaded" and data["WorkingDirectory"] == path)
    require(data["NeedDaemonReload"] == "no" and not data["DropInPaths"])
    require(not data.get("RootDirectory") and not data.get("RootImage"))
    require(data["FragmentPath"] == "/etc/systemd/system/" + name)
    trusted(data["FragmentPath"])
    user = data["User"]
    require(user and (user == "www-data" or user == pwd.getpwuid(uid).pw_name) and pwd.getpwnam(user).pw_uid != 0)


def approved(config, request):
    url = urlsplit(config["dashboard"])
    require(url.scheme == "https" and url.hostname and not url.query and not url.fragment)
    conn = http.client.HTTPSConnection(url.hostname, url.port, timeout=10)
    try:
        body = {"path": request["path"], "job": request["job"], "verifyService": "service:" + request["name"],
                "consume": request["restart"]}
        conn.request("POST", url.path.rstrip("/") + "/api/worker/site?id=" + str(request["project"]),
                     json.dumps(body), {"Content-Type": "application/json", "Authorization": "Bearer " + config["token"]})
        response = conn.getresponse()
        return response.status == 200 and json.loads(response.read(1024)).get("allowed") is True
    finally:
        conn.close()


def handle(uid, request):
    username = pwd.getpwuid(uid).pw_name
    require(uid and re.fullmatch(r"[a-zA-Z0-9_][a-zA-Z0-9_-]*", username))
    config_path = Path("/etc/project-dashboard") / (username + ".json")
    trusted(config_path)
    config = json.loads(config_path.read_text())
    path, name = request["path"], request["name"]
    require(config["username"] == username and path.startswith(config["root"].rstrip("/") + "/"))
    require(type(request["restart"]) is bool and all(type(request[k]) is int and request[k] > 0 for k in ("project", "job")))
    validate_unit(name, path, uid)
    if not approved(config, request):
        return "approval"
    if request["restart"]:
        validate_unit(name, path, uid)
        systemctl("restart", name)
        if systemctl("is-active", name) != "active":
            return "failure"
    return "ok"


if __name__ == "__main__":
    with socket.socket(fileno=0) as client:
        client.settimeout(5)
        try:
            _, peer, _ = struct.unpack("3i", client.getsockopt(socket.SOL_SOCKET, socket.SO_PEERCRED, 12))
            line = client.makefile("rb").readline(4096)
            require(line.endswith(b"\n"))
            result = handle(peer, json.loads(line))
        except (ValueError, KeyError, TypeError, AttributeError, FileNotFoundError):
            result = "policy"
        except (OSError, subprocess.SubprocessError, http.client.HTTPException):
            result = "failure"
        client.sendall((result + "\n").encode())
