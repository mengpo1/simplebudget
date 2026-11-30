"""Deliberately failing test: proves that the runner reports failures (see test_exit_codes.py)."""
import unittest


class MustFail(unittest.TestCase):
    def test_deliberate_failure(self):
        self.assertEqual(1, 2, "deliberate failure")


if __name__ == "__main__":
    unittest.main()
