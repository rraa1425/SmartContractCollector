"""Covers the Windows PermissionError/WinError 5 race in atomic_json_write():
another process (RunCollectorJob polling state.json) can transiently hold the
destination file open at the instant of Path.replace(). Run with:
  C:\\Python313\\python.exe -m unittest collector.tests.test_atomic_json_write
"""
import json
import sys
import tempfile
import unittest
from pathlib import Path
from unittest import mock

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

from collect_etherscan import atomic_json_write  # noqa: E402


class AtomicJsonWriteTest(unittest.TestCase):
    def setUp(self) -> None:
        self._tmp_dir = tempfile.TemporaryDirectory()
        self.addCleanup(self._tmp_dir.cleanup)
        self.target = Path(self._tmp_dir.name) / "state.json"

    def test_retries_past_a_transient_permission_error_and_succeeds(self) -> None:
        real_replace = Path.replace
        calls = {"count": 0}

        def flaky_replace(self: Path, target):
            calls["count"] += 1
            if calls["count"] < 3:
                raise PermissionError(5, "Access is denied")
            return real_replace(self, target)

        with mock.patch.object(Path, "replace", flaky_replace), \
                mock.patch("collect_etherscan.time.sleep", return_value=None) as mock_sleep:
            atomic_json_write(self.target, {"next_block": 42}, max_attempts=5, retry_delay=0.01)

        self.assertEqual(calls["count"], 3, "should have retried twice before succeeding")
        self.assertEqual(mock_sleep.call_count, 2, "should sleep only between failed attempts")
        self.assertEqual(
            json.loads(self.target.read_text(encoding="utf-8")),
            {"next_block": 42},
            "the JSON payload must still land correctly once the lock clears",
        )
        self.assertFalse(self.target.with_suffix(".json.tmp").exists())

    def test_raises_the_original_permission_error_once_retries_are_exhausted(self) -> None:
        def always_locked(self: Path, target):
            raise PermissionError(5, "Access is denied")

        with mock.patch.object(Path, "replace", always_locked), \
                mock.patch("collect_etherscan.time.sleep", return_value=None) as mock_sleep:
            with self.assertRaises(PermissionError):
                atomic_json_write(self.target, {"next_block": 1}, max_attempts=3, retry_delay=0.01)

        self.assertEqual(mock_sleep.call_count, 2, "sleeps between attempts, not after the final one")
        self.assertFalse(self.target.exists(), "a persistently locked target must not be reported as written")

    def test_no_lock_writes_on_the_first_attempt(self) -> None:
        with mock.patch("collect_etherscan.time.sleep") as mock_sleep:
            atomic_json_write(self.target, {"ok": True})

        mock_sleep.assert_not_called()
        self.assertEqual(json.loads(self.target.read_text(encoding="utf-8")), {"ok": True})


if __name__ == "__main__":
    unittest.main()
