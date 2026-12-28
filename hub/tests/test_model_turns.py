"""The model's turns (llm.ModelTurns): many ordinary requests at once, the photo reader alone, people first."""
import threading
import time
import unittest

import _env  # noqa: F401
from zorderz_hub import llm
from zorderz_hub.llm import ModelServer, ModelTurns, ModelUnavailable


class GateTest(unittest.TestCase):
    def test_shared_and_exclusive(self):
        t = ModelTurns()
        t.acquire_shared("m")
        t.acquire_shared("m")                                   # as many ordinary requests as ever
        self.assertFalse(t.acquire_exclusive("m", 0.05))        # the reader waits for them, then gives up
        t.release_shared("m")
        t.release_shared("m")
        self.assertTrue(t.acquire_exclusive("m", 0.05))
        self.assertFalse(t.acquire_exclusive("m", 0))           # one reader at a time
        t.acquire_shared("another")                             # another model is never held up
        t.release_shared("another")
        t0 = time.time()
        threading.Timer(0.3, t.release_exclusive, args=("m",)).start()
        waited = t.acquire_shared("m")                          # a request that comes during the read waits for it
        self.assertGreaterEqual(time.time() - t0, 0.25)
        self.assertGreaterEqual(waited, 0.25)
        t.release_shared("m")
        self.assertTrue(t.acquire_exclusive("m", 0))

    def test_a_request_never_waits_for_a_read_that_is_only_waiting(self):
        t = ModelTurns()
        t.acquire_shared("m")
        th = threading.Thread(target=t.acquire_exclusive, args=("m", 0.5))
        th.start()
        time.sleep(0.05)
        self.assertLess(t.acquire_shared("m"), 0.1)
        t.release_shared("m")
        t.release_shared("m")
        th.join()

    def test_a_read_that_never_ends_holds_nobody_for_ever(self):
        t = ModelTurns()
        t.SHARED_WAIT = 0.2
        self.assertTrue(t.acquire_exclusive("m", 0))
        self.assertLess(t.acquire_shared("m"), 1.0)


class ClientTest(unittest.TestCase):
    def lm(self, seen):
        lm = ModelServer({"url": "http://127.0.0.1:9", "timeout": 5})

        def post(path, payload, timeout=None):
            seen.append((dict(lm.turns._in), timeout))
            return {"choices": [{"message": {"content": "{}"}}]}
        lm._post = post
        return lm

    def test_every_request_takes_a_shared_turn_and_gives_it_back(self):
        seen = []
        lm = self.lm(seen)
        lm.chat("m", "s", "u", {})
        lm.chat_full("m", "s", "u", {}, turn_held=True)          # the photo reader, which holds the model already
        self.assertEqual([turn for turn, _limit in seen], [{"m": 1}, {"m": 0}])
        for _turn, limit in seen:
            self.assertAlmostEqual(limit, 5.0, delta=0.1)        # nothing held it up: its own limit
        lm._post = lambda *a, **k: (_ for _ in ()).throw(ModelUnavailable("unreachable"))
        with self.assertRaises(ModelUnavailable):
            lm.chat_full("m", "s", "u", {})
        self.assertEqual(lm.turns._in, {"m": 0})                 # also when the request failed

    def test_the_wait_comes_off_the_callers_own_limit(self):
        seen = []
        lm = self.lm(seen)
        self.assertTrue(lm.turns.acquire_exclusive("m", 0))
        threading.Timer(0.4, lm.turns.release_exclusive, args=("m",)).start()
        lm.chat_full("m", "s", "u", {}, timeout=5)
        self.assertLess(seen[0][1], 4.7)
        self.assertGreater(seen[0][1], 3.5)
        self.assertTrue(lm.turns.acquire_exclusive("m", 0))
        lm.chat_full("m", "s", "u", {}, timeout=2.2)             # never longer than its limit less 2 seconds, nor all of it
        self.assertGreaterEqual(seen[1][1], 1.0)

    def test_an_answer_written_as_a_tool_call(self):
        lm = ModelServer({"url": "http://127.0.0.1:9"})
        lm._post = lambda *a, **k: {"choices": [{"finish_reason": "tool_calls", "message": {"content": "", "tool_calls": [
            {"function": {"name": "note_read", "arguments": {"when": "none"}}}]}}]}
        self.assertEqual(lm.chat_full("m", "s", "u", {}, tool_calls=True)["text"], '{"when": "none"}')
        self.assertEqual(lm.chat_full("m", "s", "u", {})["text"], "")          # only for callers who know the shape
        self.assertIs(llm.ModelTurns, type(lm.turns))


if __name__ == "__main__":
    unittest.main()
