"""Transcribe one call recording on this server, and print the words.

Run by `php artisan ezbizi:transcribe-lead-calls` (CallTranscripts) with the
interpreter in /opt/whisper/venv, where faster-whisper and the model live
(installed 2026-09-29; see deploy/ezbizi-transcribe.service). The audio never
leaves the box.

distil-large-v3, int8, 4 threads: measured 9x faster than the call on this
box's Xeon (a 6-minute call in 40 s). Usage: whisper-transcribe.py <audio file>

A good neighbour (desk 11-30: load 16 on 16 cores, the app laggy): lowest CPU
and disk priority, 4 threads, one transcription at a time on the box. People
using the app come first; a backlog takes longer.
"""
import fcntl
import os
import subprocess
import sys

os.environ.setdefault("OMP_NUM_THREADS", "4")
os.nice(19 - os.nice(0))
subprocess.run(["ionice", "-c3", "-p", str(os.getpid())], check=False)
# One at a time: the lock is released when this process ends, however it ends.
# --locked: the caller holds it already (Field, so its clock runs only once it does).
if "--locked" not in sys.argv:
    lock = open("/opt/whisper/transcribe.lock", "w")
    fcntl.flock(lock, fcntl.LOCK_EX)

from faster_whisper import WhisperModel  # noqa: E402 (after the thread cap)

model = WhisperModel(
    "distil-large-v3",
    device="cpu",
    compute_type="int8",
    cpu_threads=4,
    download_root="/opt/whisper/models",
    local_files_only=True,
)
segments, _ = model.transcribe(
    sys.argv[1],
    language="en",
    vad_filter=True,
    beam_size=1,
    initial_prompt="Thank you for calling A-1 Chimney. Chimney sweep, fireplace, flue, "
    "chimney inspection, level 2 inspection, liner, crown, damper.",
)
if "--json" in sys.argv:
    # Segments with times, for Field's one-minute chunks (2026-11-03).
    import json
    print(json.dumps([{"start_s": round(s.start, 2), "end_s": round(s.end, 2), "text": s.text.strip()} for s in segments if s.text.strip()]))
else:
    print(" ".join(s.text.strip() for s in segments).strip())
