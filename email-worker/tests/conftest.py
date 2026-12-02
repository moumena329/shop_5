import sys
from pathlib import Path

TESTS_DIR = Path(__file__).resolve().parent
WORKER_DIR = TESTS_DIR.parent
SHARED_OBS_DIR = WORKER_DIR.parent / "observability_py"

for path in (str(WORKER_DIR), str(SHARED_OBS_DIR)):
    if path not in sys.path:
        sys.path.insert(0, path)
