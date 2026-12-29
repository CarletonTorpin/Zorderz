"""The question reader on the example packs, for the tests that ask it questions without a store."""
import datetime as dt

import _env  # noqa: F401
from zorderz_hub import names, region
from zorderz_hub.pack import load_pack
from zorderz_hub.understand import read as R
from zorderz_hub.understand import terms as T

PACK_DIR = names.PACK_DIR
ANCHOR, TODAY, FIRST = dt.date(2025, 8, 31), dt.date(2025, 9, 15), dt.date(2024, 3, 4)
REPAIR, NEW = "Repairs", "Installation"


def context(terms=None, pack=None):
    region.load({"region_dir": str(names.REGION_DIR)})
    pack = pack or load_pack(PACK_DIR)
    return R.Context(terms or T.build(pack, PACK_DIR), anchor=ANCHOR, today=TODAY, first=FIRST, pack=pack)


def filters(reading, key):
    return (reading.spec.get("filters") or {}).get(key) or []
