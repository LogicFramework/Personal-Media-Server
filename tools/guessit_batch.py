#!/usr/bin/env python3
"""Recognize a batch of media file names with GuessIt (docs/ARCHITECTURE.md section 4).

stdin:  one JSON object per line: {"id": 0, "path": "Show/Season 1/file.mkv", "type": "episode"}
        "type" is "movie", "episode" or null. Paths are names only; nothing is opened.
stdout: one JSON object per input line, in order:
        {"id": 0, "ok": true, "result": {...}} or {"id": 0, "ok": false, "error": "..."}
"""

import json
import sys

from guessit import guessit


def recognize(line):
    request_id = None
    try:
        request = json.loads(line)
        request_id = request.get("id")
        options = {"no_user_config": True}
        if request.get("type") in ("movie", "episode"):
            options["type"] = request["type"]
        result = dict(guessit(request["path"], options))
        # Languages, countries, dates and sizes become strings.
        return json.dumps({"id": request_id, "ok": True, "result": result}, default=str)
    except Exception as error:  # one bad name must not lose the batch
        message = "%s: %s" % (type(error).__name__, str(error)[:300])
        return json.dumps({"id": request_id, "ok": False, "error": message})


def main():
    sys.stdin.reconfigure(encoding="utf-8", errors="replace")
    for line in sys.stdin:
        if line.strip():
            # json.dumps escapes everything outside ASCII, so the output encoding is irrelevant.
            sys.stdout.write(recognize(line) + "\n")


if __name__ == "__main__":
    main()
