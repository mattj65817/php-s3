#!/usr/bin/env python3
# Copyright 2026 codaipro — Lucky Yaduvanshi (https://luckyyaduvanshi.in)
# Original source: https://github.com/Luckyyaduvanshiofficial/php-s3
#
# Licensed under the Apache License, Version 2.0 (the "License");
# you may not use this file except in compliance with the License.
# You may obtain a copy of the License at
#
#     http://www.apache.org/licenses/LICENSE-2.0
#
# Unless required by applicable law or agreed to in writing, software
# distributed under the License is distributed on an "AS IS" BASIS,
# WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
# See the License for the specific language governing permissions and
# limitations under the License.

"""Local webhook receiver: display JSON events on stdout, never bearer tokens."""

import hmac
import json
import os
import threading
from datetime import datetime, timezone
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer


TOKEN = os.environ.get("WEBHOOK_BEARER_TOKEN", "")
OUTPUT_LOCK = threading.Lock()
MAX_BODY_BYTES = 1024 * 1024


class Receiver(BaseHTTPRequestHandler):
    def reply(self, status, message):
        body = json.dumps({"message": message}).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        self.reply(200 if self.path == "/health" else 404, "Ready" if self.path == "/health" else "Not found")

    def do_POST(self):
        self.connection.settimeout(10)
        if TOKEN and not hmac.compare_digest(
            self.headers.get("Authorization", "").encode(),
            ("Bearer " + TOKEN).encode(),
        ):
            self.reply(401, "Unauthorized")
            return
        try:
            length = int(self.headers.get("Content-Length", ""))
        except ValueError:
            self.reply(400, "A valid Content-Length is required")
            return
        if not 0 < length <= MAX_BODY_BYTES:
            self.reply(413, "Expected a JSON body of at most 1 MiB")
            return
        try:
            raw = self.rfile.read(length)
            if len(raw) != length:
                self.reply(400, "Incomplete body")
                return
            event = json.loads(raw)
        except (ValueError, TimeoutError):
            self.reply(400, "Invalid JSON or read timeout")
            return
        with OUTPUT_LOCK:
            print(json.dumps({
                "receivedAt": datetime.now(timezone.utc).isoformat(),
                "path": self.path,
                "event": event,
            }, indent=2, ensure_ascii=True), flush=True)
        self.reply(202, "Event received")

    def log_message(self, format, *args):
        # Events go to stdout; omit noisy health checks and request headers.
        if self.path != "/health":
            with OUTPUT_LOCK:
                print(format % args, flush=True)


if __name__ == "__main__":
    print("Webhook receiver listening on :8080; POST JSON to /storage/events.", flush=True)
    print("Bearer authentication " + ("enabled." if TOKEN else "disabled (local testing only)."), flush=True)
    ThreadingHTTPServer(("0.0.0.0", 8080), Receiver).serve_forever()
