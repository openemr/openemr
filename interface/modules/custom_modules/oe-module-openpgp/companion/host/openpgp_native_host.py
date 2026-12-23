#!/usr/bin/env python3
"""
Native messaging host for OpenEMR OpenPGP card operations.

The host performs exactly four operations: sign, decrypt, card_status, certify.
PIN entry goes through GnuPG pinentry or the card. The PIN is never accepted
from the browser and never sent to the server.
"""

from __future__ import annotations

import json
import os
import shutil
import struct
import subprocess
import sys
from typing import Any


ALLOWED_OPS = {"sign", "decrypt", "card_status", "certify"}


def read_message() -> dict[str, Any] | None:
    raw_len = sys.stdin.buffer.read(4)
    if len(raw_len) < 4:
        return None
    (length,) = struct.unpack("<I", raw_len)
    if length <= 0 or length > 10_000_000:
        return None
    data = sys.stdin.buffer.read(length)
    if len(data) < length:
        return None
    parsed = json.loads(data.decode("utf-8"))
    if not isinstance(parsed, dict):
        return None
    return parsed


def write_message(payload: dict[str, Any]) -> None:
    encoded = json.dumps(payload, separators=(",", ":")).encode("utf-8")
    sys.stdout.buffer.write(struct.pack("<I", len(encoded)))
    sys.stdout.buffer.write(encoded)
    sys.stdout.buffer.flush()


def gpg_bin() -> str:
    found = shutil.which("gpg")
    if not found:
        raise RuntimeError("gpg not found")
    return found


def gpgme_json_bin() -> str | None:
    return shutil.which("gpgme-json")


def run_gpg(args: list[str], stdin: str | None = None) -> subprocess.CompletedProcess[str]:
    env = os.environ.copy()
    env["LC_ALL"] = "C"
    return subprocess.run(
        [gpg_bin(), *args],
        input=stdin,
        text=True,
        capture_output=True,
        env=env,
        check=False,
    )


def card_present() -> bool:
    proc = run_gpg(["--batch", "--card-status"])
    out = (proc.stdout or "") + (proc.stderr or "")
    if proc.returncode != 0:
        return False
    lowered = out.lower()
    if "no card" in lowered or "card error" in lowered:
        return False
    return "reader" in lowered or "application id" in lowered or "serial" in lowered or proc.returncode == 0


def sign_payload(payload: str) -> str:
    helper = gpgme_json_bin()
    if helper is not None:
        proc = subprocess.run(
            [helper],
            input=json.dumps({"op": "sign", "data": payload, "armor": True}),
            text=True,
            capture_output=True,
            check=False,
        )
        if proc.returncode == 0 and proc.stdout:
            try:
                parsed = json.loads(proc.stdout)
            except json.JSONDecodeError:
                parsed = None
            if isinstance(parsed, dict):
                sig = parsed.get("signature") or parsed.get("data")
                if isinstance(sig, str) and sig != "":
                    return sig
    proc = run_gpg(
        ["--batch", "--yes", "--detach-sign", "--armor", "--output", "-"],
        stdin=payload,
    )
    if proc.returncode != 0 or not proc.stdout:
        raise RuntimeError("sign failed")
    return proc.stdout


def decrypt_payload(ciphertext: str) -> str:
    proc = run_gpg(["--batch", "--yes", "--decrypt"], stdin=ciphertext)
    if proc.returncode != 0:
        raise RuntimeError("decrypt failed")
    return proc.stdout


def certify_key(fingerprint: str, notation: str | None) -> str:
    args = ["--batch", "--yes"]
    if notation:
        args.extend(["--cert-notation", notation])
    args.extend(["--quick-sign-key", fingerprint])
    proc = run_gpg(args)
    if proc.returncode != 0:
        raise RuntimeError("certify failed")
    export = run_gpg(["--batch", "--armor", "--export", fingerprint])
    if export.returncode != 0 or not export.stdout:
        raise RuntimeError("export certified key failed")
    return export.stdout


def handle(message: dict[str, Any]) -> dict[str, Any]:
    op = message.get("op")
    if op not in ALLOWED_OPS:
        return {"ok": False, "error": "unsupported operation"}
    if "pin" in message or "passphrase" in message:
        return {"ok": False, "error": "PIN must not be sent to the host"}
    try:
        if op == "card_status":
            return {"ok": True, "present": card_present()}
        if op == "sign":
            payload = message.get("payload")
            if not isinstance(payload, str) or payload == "":
                return {"ok": False, "error": "payload required"}
            return {"ok": True, "signature": sign_payload(payload)}
        if op == "decrypt":
            ciphertext = message.get("ciphertext")
            if not isinstance(ciphertext, str) or ciphertext == "":
                return {"ok": False, "error": "ciphertext required"}
            return {"ok": True, "plaintext": decrypt_payload(ciphertext)}
        fingerprint = message.get("fingerprint")
        if not isinstance(fingerprint, str) or fingerprint == "":
            return {"ok": False, "error": "fingerprint required"}
        notation = message.get("notation")
        notation_s = notation if isinstance(notation, str) else None
        return {"ok": True, "certified_key": certify_key(fingerprint, notation_s)}
    except RuntimeError as exc:
        return {"ok": False, "error": str(exc)}


def main() -> int:
    while True:
        message = read_message()
        if message is None:
            return 0
        write_message(handle(message))


if __name__ == "__main__":
    raise SystemExit(main())
