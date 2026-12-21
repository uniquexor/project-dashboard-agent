"""Linux policy tests. No real service or network calls."""
import os
from pathlib import Path
import sys
import unittest
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "bin/agent"))
import restart


class PolicyTests(unittest.TestCase):
    def setUp(self):
        self.uid = os.getuid()
        self.path = str(Path.cwd().resolve())
        self.name = "example.service"
        self.data = dict(Id=self.name, LoadState="loaded", User="www-data", WorkingDirectory=self.path,
                         NeedDaemonReload="no", DropInPaths="", FragmentPath="/etc/systemd/system/" + self.name)

    def validate(self, **args):
        data = dict(self.data, **args)
        with patch.object(restart, "trusted") as trusted, patch.object(restart, "systemctl") as command:
            command.return_value = "\n".join(k + "=" + v for k, v in data.items())
            restart.validate_unit(self.name, self.path, self.uid)
            trusted.assert_called_once_with(self.data["FragmentPath"])

    def test_owner_and_web_user(self):
        self.validate()
        self.validate(User=restart.pwd.getpwuid(self.uid).pw_name)

    def test_unsafe_units(self):
        for args in (dict(User="root"), dict(User=""), dict(User="nobody"), dict(Id="other.service"),
                     dict(WorkingDirectory=self.path + "/subdir"), dict(WorkingDirectory=""),
                     dict(NeedDaemonReload="yes"), dict(DropInPaths="/tmp/unsafe.conf"),
                     dict(FragmentPath="/tmp/example.service"), dict(RootDirectory="/tmp")):
            with self.subTest(args=args), self.assertRaises(ValueError):
                self.validate(**args)

    def test_no_command_for_unapproved_request(self):
        user = restart.pwd.getpwuid(self.uid).pw_name
        config = '{"username":"' + user + '","root":"/"}'
        request = dict(project=1, job=2, path=self.path, name=self.name, restart=True)
        with patch.object(restart, "trusted"), patch.object(Path, "read_text", return_value=config), \
                patch.object(restart, "validate_unit"), patch.object(restart, "approved") as check, \
                patch.object(restart, "systemctl", return_value="active") as command:
            check.return_value = False
            self.assertEqual(restart.handle(self.uid, request), "approval")
            command.assert_not_called()
            check.return_value = True
            self.assertEqual(restart.handle(self.uid, dict(request, restart=False)), "ok")
            command.assert_not_called()
            self.assertEqual(restart.handle(self.uid, request), "ok")
            self.assertEqual(command.call_count, 2)
            command.assert_any_call("restart", self.name)
            command.assert_any_call("is-active", self.name)


if __name__ == "__main__":
    unittest.main()
