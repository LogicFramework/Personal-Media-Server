#!/usr/bin/env python3
"""Recognize a batch of media file names with GuessIt (docs/ARCHITECTURE.md section 4).

stdin:  one JSON object per line: {"id": 0, "path": "Show/Season 1/file.mkv", "type": "episode"}
        "type" is "movie", "episode" or null. Paths are names only; nothing is opened.
stdout: one JSON object per input line, in order:
        {"id": 0, "ok": true, "result": {...}} or {"id": 0, "ok": false, "error": "..."}
"""

import json
import re
import sys

from guessit import guessit


# Quotation marks around a word ("Payitaht" Abdulhamid 34) make GuessIt drop the quoted
# word from the title; they carry no meaning in a file name.
QUOTES = re.compile('["“”„‟″‶＂]')


def recognize(line):
    request_id = None
    try:
        request = json.loads(line)
        request_id = request.get("id")
        options = {"no_user_config": True}
        if request.get("type") in ("movie", "episode"):
            options["type"] = request["type"]
        path = QUOTES.sub(" ", request["path"])
        result = dict(guessit(path, options))
        # A folder named after the release ("Show/Show.S01E01.1080p.VOYO.WEB/Show.S01E01...mkv")
        # can make GuessIt take a tag such as the streaming service for the title. The file
        # name alone often reads better, so it is offered next to the path's answer.
        if "/" in path:
            file_title = dict(guessit(path.rsplit("/", 1)[1], options)).get("title")
            if file_title is not None:
                result["file_title"] = file_title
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
