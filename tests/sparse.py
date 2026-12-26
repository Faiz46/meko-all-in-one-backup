"""Create a disposable test file. Pass an unused path on a sparse-capable filesystem."""
import os
import sys
from pathlib import Path

path = Path(sys.argv[1])
with path.open("xb") as stream:
    stream.truncate(20 << 30)
    for i in range(20):
        stream.seek((i << 30) + 12345)
        stream.write(os.urandom(12 << 20))
    stream.seek((20 << 30) - 32)
    stream.write(os.urandom(32))
print(path.stat().st_size, "logical bytes", path.stat().st_blocks * 512, "allocated bytes")
