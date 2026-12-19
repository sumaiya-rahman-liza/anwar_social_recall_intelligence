#!/usr/bin/env python3
"""
Turn Anwar_Group_Brand_Profile_and_Competitor final.xlsx into
database/002_seed_brands.sql.

Why a generator and not hand-written SQL
----------------------------------------
The workbook will be revised -- its own Data Dictionary sheet has a
"Verification Status" column with "To confirm" all over it. When it is,
re-run this and diff the SQL, rather than re-typing sixty brand names.

Why the mapping is written out below instead of parsed
-------------------------------------------------------
The Brand Register sheet uses merged cells in the SBU column, and the
merge is off by one row in three places: openpyxl (and Excel's own
filter) hand back the product rows attached to the WRONG company.
Specifically, in the sheet as delivered:

  * "Appliances / Water Treatment -> Filter [AOPL]" sits on the
    Anwar Cement Limited row, but the product itself is tagged [AOPL],
    so it is A1 Polymer's.
  * "PPC -> Shaktiman Cement" sits on the Anwar Ispat Limited row.
    Shaktiman is Anwar Cement's brand.
  * "Reinforcement Steel -> B420 DWR" sits on the Anwar Cement Sheet
    row. It is Anwar Ispat's.

Parsing the sheet faithfully would reproduce those three errors. So the
corrected mapping is stated here as the source of truth, and the script
then reads the workbook and ASSERTS that every competitor string it
finds is accounted for -- which is what stops this file from silently
drifting away from the workbook. Run it; if the workbook gains a brand
this script does not know, it says so and exits non-zero.
"""

import re
import sys
from pathlib import Path

import openpyxl

XLSX = Path(r"D:\Documents\Desktop\Anwar_Group_Brand_Profile_and_Competitor final.xlsx")
OUT = Path(__file__).resolve().parent.parent / "database" / "002_seed_brands.sql"

# ---------------------------------------------------------------
#  Anwar's own brands, per SBU. sbu_id matches aop_mkt.sbu.id --
#  1 A1 Polymer, 2 Anwar Cement, 3 Anwar Ispat, 4 Anwar Cement Sheet.
#
#  `page` is the name of the Facebook Page in aop_mkt.dm_pages where
#  one is already connected. Those five become OWNED channels; the
#  rest start UNRESOLVED like any competitor.
# ---------------------------------------------------------------
OWN = [
    # (sbu, slug, name, company, fb page name or None)
    (1, "a1-polymer",        "A1 Polymer",                  "A1 Polymer Limited",          "A1 Polymer"),
    (1, "a1-pump",           "A1 Pump",                     "A1 Trading Co.",              None),
    (1, "anwar-galvanizing", "Anwar Galvanizing (AGL)",     "Anwar Galvanizing Ltd.",      None),
    (2, "anwar-cement",      "Anwar Cement",                "Anwar Cement Limited",        "Anwar Cement"),
    (2, "anwar-xcel",        "Anwar Xcel",                  "Anwar Cement Limited",        None),
    (2, "shaktiman-cement",  "Shaktiman Cement",            "Anwar Cement Limited",        None),
    (2, "lion-cement",       "Lion Cement",                 "Anwar Cement Limited",        None),
    (3, "anwar-ispat",       "Anwar Ispat",                 "Anwar Ispat Limited",         "Anwar Ispat"),
    (4, "anwar-cement-sheet","Anwar Cement Sheet",          "Anwar Cement Sheet Limited",  "Cement Sheet"),
    (4, "anwar-duraroof",    "Anwar DuraRoof",              "Anwar Cement Sheet Limited",  "Dura Roof"),
    (4, "anwar-colour-sheet","Anwar Colored Cement Sheet",  "Anwar Cement Sheet Limited",  None),
]

# ---------------------------------------------------------------
#  Markets, corrected. (code, sbu, name, category, own brand slugs,
#  competitor labels exactly as the workbook writes them)
# ---------------------------------------------------------------
PIPE_RIVALS = ["RFL", "AKIJ", "LIRA", "NPOLY", "NMD", "MADINA", "Smart",
               "Sajan", "Shilmon", "Gazi", "Matador"]
ROOF_RIVALS = ["Morium", "Shymoli", "Woodland", "Aramit"]

MARKETS = [
    ("PIPE_UPVC", 1, "uPVC Pipe", "Pipes",
     ["a1-polymer"], PIPE_RIVALS),
    ("FITTINGS_UPVC", 1, "uPVC Fittings", "Fittings",
     ["a1-polymer"], PIPE_RIVALS),
    ("FITTINGS_GI", 1, "GI Fittings", "Fittings",
     ["anwar-galvanizing"], ["HG", "RFL", "ABM", "Hatim"]),
    ("PUMPS", 1, "Pumps", "Pumps",
     ["a1-pump"], ["RFL", "Gazi", "MADINA", "NMD", "ACI"]),
    ("BATH_FITTINGS", 1, "Bathroom Fittings", "Bathroom Fittings",
     ["a1-polymer"], ["RFL", "NPOLY", "Sajan", "NMD"]),
    ("PLUMB_ACC", 1, "Plumbing Accessories", "Plumbing Accessories",
     ["a1-polymer"], ["NPOLY", "MADINA", "Sajan"]),
    ("WATER_TANK", 1, "Water Tank / Storage", "Water Storage",
     ["a1-polymer"], ["Gazi", "MADINA", "NPOLY", "Smart", "Sajan", "NMD"]),
    # moved off the Anwar Cement row -- the product is tagged [AOPL]
    ("WATER_FILTER", 1, "Water Filter", "Appliances / Water Treatment",
     ["a1-polymer"], ["RFL", "NMD"]),

    ("CEM_PCC", 2, "PCC - Portland Composite Cement", "Cement",
     ["anwar-cement", "shaktiman-cement", "lion-cement"],
     ["Shah", "Seven Ring", "Crown", "Fresh", "Premier", "Lafarge/Holcim", "Akij",
      "Scan", "Bashundhara", "Aman", "Confidence", "Diamond", "5 Rings", "7 Horse",
      "Mir Cement"]),
    ("CEM_PC", 2, "PC - Portland Cement", "Cement",
     ["anwar-xcel"],
     ["Shah", "Seven Ring", "Crown", "Bashundhara", "Lafarge/Holcim", "Fresh",
      "Premier", "Akij", "Scan", "Aman", "Confidence", "Diamond", "5 Rings",
      "7 Horse"]),
    # moved off the Anwar Ispat row -- Shaktiman is Anwar Cement's brand
    ("CEM_PPC", 2, "PPC - Portland Pozzolana Cement", "Cement",
     ["shaktiman-cement"],
     ["Insee", "Crown", "Bashundhara", "Shah", "Premier", "Akij", "Tiger",
      "Mir Cement"]),

    ("RB_B600DR", 3, "Rebar B600D-R", "Reinforcement Steel / Rebar",
     ["anwar-ispat"], ["BSRM", "KSRM", "GPH", "AKS", "SCRM", "RAHIM"]),
    ("RB_B500DWR", 3, "Rebar B500 DWR", "Reinforcement Steel / Rebar",
     ["anwar-ispat"], ["AKS", "KSRM", "GPH", "AKIJ", "BSRM", "SCRM", "RAHIM"]),
    # moved off the Anwar Cement Sheet row
    ("RB_B420DWR", 3, "Rebar B420 DWR", "Reinforcement Steel / Rebar",
     ["anwar-ispat"], ["KSRM", "GPH", "AKIJ", "BSRM", "AKS", "SCRM", "RAHIM"]),

    ("ROOF_FC", 4, "Fibre Cement Roofing Sheet", "Roofing Materials",
     ["anwar-cement-sheet"], ROOF_RIVALS),
    ("ROOF_FC_COLOUR", 4, "Coloured Fibre Cement Roofing Sheet", "Roofing Materials",
     ["anwar-colour-sheet"], ROOF_RIVALS),
    ("ROOF_IND", 4, "Industrial Roofing Sheet", "Roofing Materials",
     ["anwar-duraroof"], ROOF_RIVALS),
    ("ROOF_ACC", 4, "Roofing Accessories", "Roofing Materials",
     ["anwar-cement-sheet"], ROOF_RIVALS),
    ("FIX_ACC", 4, "Fixing Accessories", "Roofing Materials",
     ["anwar-cement-sheet"], ROOF_RIVALS),
]

# ---------------------------------------------------------------
#  Competitor labels -> (slug, display name, legal entity, note)
#
#  The legal entity is filled ONLY where it is not in doubt. An empty
#  company plus a note is the honest answer for a three-letter label
#  nobody outside the sales team can expand with confidence, and it
#  matches the workbook's own instruction to flag rather than assume.
# ---------------------------------------------------------------
RIVALS = {
    # -- pipes, fittings, plumbing, tanks, pumps
    "RFL":            ("rfl", "RFL", "PRAN-RFL Group", ""),
    "AKIJ":           ("akij", "Akij", "Akij Group", "Akij competes in pipes, cement and steel. Kept as one brand; split per market if the Pages turn out to be separate."),
    "Akij":           ("akij", "Akij", "Akij Group", ""),
    "LIRA":           ("lira", "Lira", "", "Confirm legal entity."),
    "NPOLY":          ("npoly", "National Polymer (NPOLY)", "National Polymer Industries PLC", ""),
    "NMD":            ("nmd", "NMD", "", "Three-letter label from the sales team. Confirm the legal entity before anyone searches for its Page."),
    "MADINA":         ("madina", "Madina", "Madina Group", ""),
    "Smart":          ("smart", "Smart", "", "Confirm legal entity."),
    "Sajan":          ("sajan", "Sajan", "", "Confirm legal entity."),
    "Shilmon":        ("shilmon", "Shilmon", "", "Confirm legal entity and spelling."),
    "Gazi":           ("gazi", "Gazi", "Gazi Group", ""),
    "Matador":        ("matador", "Matador", "Matador Group", ""),
    "HG":             ("hg", "HG", "", "Confirm legal entity."),
    "ABM":            ("abm", "ABM", "", "Confirm legal entity."),
    "Hatim":          ("hatim", "Hatim", "Hatim Group", ""),
    "ACI":            ("aci", "ACI", "ACI Limited", ""),
    # -- cement
    "Shah":           ("shah-cement", "Shah Cement", "Abul Khair Group", ""),
    "Seven Ring":     ("seven-rings", "Seven Rings Cement", "Shun Shing Group", ""),
    "Crown":          ("crown-cement", "Crown Cement", "M.I. Cement Factory PLC", ""),
    "Fresh":          ("fresh-cement", "Fresh Cement", "Meghna Group of Industries", ""),
    "Premier":        ("premier-cement", "Premier Cement", "Premier Cement Mills PLC", ""),
    "Lafarge/Holcim": ("lafargeholcim", "LafargeHolcim", "LafargeHolcim Bangladesh PLC", "LafargeHolcim Bangladesh and INSEE are the same business - Siam City Cement owns both. The workbook lists them as two competitors in two markets. Confirm whether they should be merged."),
    "Insee":          ("insee", "INSEE", "Siam City Cement (Bangladesh)", "See the LafargeHolcim note - probably the same entity."),
    "Scan":           ("scan-cement", "Scan Cement", "Heidelberg Materials Bangladesh", ""),
    "Bashundhara":    ("bashundhara", "Bashundhara Cement", "Bashundhara Group", ""),
    "Aman":           ("aman-cement", "Aman Cement", "Aman Group", ""),
    "Confidence":     ("confidence-cement", "Confidence Cement", "Confidence Cement PLC", ""),
    "Diamond":        ("diamond-cement", "Diamond Cement", "", "Confirm legal entity."),
    "5 Rings":        ("five-rings", "Five Rings Cement", "", "Confirm whether this is distinct from Seven Rings."),
    "7 Horse":        ("seven-horse", "Seven Horse Cement", "", "Confirm legal entity."),
    "Mir Cement":     ("mir-cement", "Mir Cement", "Mir Group", ""),
    "Tiger":          ("tiger-cement", "Tiger Cement", "", "Confirm legal entity. Note A1 Polymer also has an internal branch called Tiger - not the same thing."),
    # -- steel
    "BSRM":           ("bsrm", "BSRM", "BSRM Group of Companies", ""),
    "KSRM":           ("ksrm", "KSRM", "Kabir Steel Re-Rolling Mills", ""),
    "GPH":            ("gph", "GPH Ispat", "GPH Ispat PLC", ""),
    "AKS":            ("aks", "AKS", "Abul Khair Steel", ""),
    "SCRM":           ("scrm", "SCRM", "", "Confirm legal entity."),
    "RAHIM":          ("rahim-steel", "Rahim Steel", "Rahim Steel Mills Ltd", ""),
    # -- roofing
    "Morium":         ("morium", "Morium", "", "Confirm legal entity and spelling."),
    "Shymoli":        ("shymoli", "Shyamoli", "", "Workbook spells it Shymoli. Confirm."),
    "Woodland":       ("woodland", "Woodland", "", "Confirm legal entity."),
    "Aramit":         ("aramit", "Aramit", "Aramit Cement PLC", ""),
}

# Labels that appear in the workbook's Key Competitors column but are
# NOT companies, so they must not become brand rows.
NOT_A_BRAND = {
    "Import": "Not a company -- 'Import' describes imported GI fittings as a source of supply, so it has no Page to track. Recorded here so the next person does not go looking for it.",
}

# Which platforms get a channel row for every brand. Facebook and
# YouTube because that is where Bangladeshi building-materials
# marketing actually happens; Instagram and TikTok because the four
# units are starting to post there and a blind spot you can see is
# worth more than one you cannot.
PLATFORMS = ["FACEBOOK", "YOUTUBE", "INSTAGRAM", "TIKTOK"]


def q(s):
    """Quote for MySQL."""
    if s is None:
        return "NULL"
    return "'" + str(s).replace("\\", "\\\\").replace("'", "''") + "'"


def audit_workbook():
    """Read the sheet and check we have not missed a competitor."""
    wb = openpyxl.load_workbook(XLSX, data_only=True)
    ws = wb["Brand Register"]
    found = set()
    for row in ws.iter_rows(min_row=2, values_only=True):
        # Column F. The header row merges oddly and reads as 8 labels
        # across 7 columns, so the index is taken from the data rows:
        # 0 SBU · 1 Brand · 2 Business Category · 3 Products Category
        # 4 Products · 5 Key Competitors · 6 Notes.
        cell = row[5]
        if not cell:
            continue
        for part in re.split(r"[,\n;]+", str(cell)):
            name = part.strip()
            # The cell is prose as often as it is a list. Peel off, in
            # order: a "uPVC fittings: RFL" category prefix, a trailing
            # "(mouldings)" or "[Pump]" qualifier, and a stray full stop
            # ("7 Horse."). What is left is the brand label itself.
            name = re.sub(r"^[^:]{0,30}fittings\s*:\s*", "", name, flags=re.I)
            name = re.sub(r"\s*[\(\[][^)\]]*[\)\]]\s*$", "", name).strip()
            name = name.rstrip(".").strip()
            if not name or name.lower() in ("rown",):
                # "rown" is a typo for Crown in the PPC row of the sheet
                found.add("Crown")
                continue
            found.add(name)
    known = set(RIVALS) | set(NOT_A_BRAND)
    unknown = {f for f in found if f not in known}
    if unknown:
        print("Competitor labels in the workbook that this script does not "
              "know how to map:", file=sys.stderr)
        for u in sorted(unknown):
            print(f"  - {u!r}", file=sys.stderr)
        print("Add them to RIVALS (or NOT_A_BRAND) and re-run.", file=sys.stderr)
        sys.exit(1)
    unused = {k for k in RIVALS if k not in found}
    if unused:
        print(f"note: RIVALS keys not present in the workbook: {sorted(unused)}")
    print(f"audited {len(found)} distinct competitor labels from the workbook -- all mapped")
    return found


def main():
    audit_workbook()

    # de-duplicate competitors by slug
    rivals = {}
    for label, (slug, name, company, note) in RIVALS.items():
        if slug not in rivals:
            rivals[slug] = (name, company, note)
        elif note and not rivals[slug][2]:
            rivals[slug] = (rivals[slug][0], rivals[slug][1], note)

    L = []
    w = L.append
    w("-- ============================================================")
    w("--  002 · Brands, markets and the competitor set")
    w("--")
    w("--  GENERATED by tools/build_seed.py from")
    w("--  Anwar_Group_Brand_Profile_and_Competitor final.xlsx.")
    w("--  Edit the generator, not this file.")
    w("--")
    w("--  Three rows were moved from the company the spreadsheet's")
    w("--  merged cells attached them to, to the one that actually owns")
    w("--  the product -- Water Filter to A1 Polymer, PPC/Shaktiman to")
    w("--  Anwar Cement, Rebar B420 DWR to Anwar Ispat. tools/build_seed.py")
    w("--  says why.")
    w("--")
    w("--  Every channel is seeded UNRESOLVED except the five Facebook")
    w("--  Pages already connected in the marketing app. That is")
    w("--  deliberate: the handles are not known yet, and a brand with")
    w("--  no handle has to show up as a gap to be filled, not as a")
    w("--  competitor with no followers.")
    w("-- ============================================================")
    w("")
    w("SET NAMES utf8mb4;")
    w("")

    # -- markets
    w("-- ---------- markets ----------")
    w("INSERT INTO sl_market (code, sbu_id, name, category, sort_order) VALUES")
    rows = [f"  ({q(c)}, {s}, {q(n)}, {q(cat)}, {i * 10})"
            for i, (c, s, n, cat, _, _) in enumerate(MARKETS, 1)]
    w(",\n".join(rows))
    w("ON DUPLICATE KEY UPDATE name = VALUES(name), category = VALUES(category),")
    w("  sbu_id = VALUES(sbu_id), sort_order = VALUES(sort_order);")
    w("")

    # -- own brands
    w("-- ---------- Anwar brands ----------")
    w("INSERT INTO sl_brand (kind, sbu_id, slug, name, company, tier, notes) VALUES")
    rows = [f"  ('OWN', {sbu}, {q(slug)}, {q(name)}, {q(co)}, 'KEY', '')"
            for sbu, slug, name, co, _ in OWN]
    w(",\n".join(rows))
    w("ON DUPLICATE KEY UPDATE name = VALUES(name), company = VALUES(company),")
    w("  sbu_id = VALUES(sbu_id), kind = VALUES(kind);")
    w("")

    # -- competitors
    w("-- ---------- competitors ----------")
    w("-- tier stays UNCLASSIFIED: the workbook's Data Dictionary says")
    w("-- \"Do not classify until market/management confirms.\"")
    w("INSERT INTO sl_brand (kind, slug, name, company, tier, notes) VALUES")
    rows = [f"  ('COMPETITOR', {q(slug)}, {q(name)}, {q(co)}, 'UNCLASSIFIED', {q(note)})"
            for slug, (name, co, note) in sorted(rivals.items())]
    w(",\n".join(rows))
    w("ON DUPLICATE KEY UPDATE name = VALUES(name), company = VALUES(company),")
    w("  notes = VALUES(notes);")
    w("")

    # -- brand x market
    w("-- ---------- who fights where ----------")
    pairs = []
    for code, sbu, _n, _c, owns, rivs in MARKETS:
        for slug in owns:
            pairs.append((slug, code))
        for label in rivs:
            pairs.append((RIVALS[label][0], code))
    seen, uniq = set(), []
    for p in pairs:
        if p not in seen:
            seen.add(p)
            uniq.append(p)
    w("INSERT IGNORE INTO sl_brand_market (brand_id, market_id)")
    w("SELECT b.id, m.id FROM sl_brand b JOIN sl_market m ON 1=1")
    w("WHERE (b.slug, m.code) IN (")
    w(",\n".join(f"  ({q(s)}, {q(c)})" for s, c in uniq))
    w(");")
    w("")

    # -- channels
    w("-- ---------- channels: the worklist ----------")
    w("-- One row per brand per platform, all UNRESOLVED. Filling in a")
    w("-- handle is what turns one into a tracked channel:")
    w("--   YouTube  bin/resolve-channels.php finds most of them by name")
    w("--   the rest  Channels screen, by hand, once")
    w("INSERT IGNORE INTO sl_channel (brand_id, platform, access)")
    w("SELECT b.id, p.code, 'UNRESOLVED'")
    w("  FROM sl_brand b JOIN sl_platform p ON p.code IN (")
    w("    " + ", ".join(q(p) for p in PLATFORMS))
    w("  );")
    w("")
    w("-- The five Facebook Pages the marketing app already holds tokens")
    w("-- for. `handle` is the Page's name as dm_pages spells it, which is")
    w("-- what FacebookOwnCollector matches on to find the right row and")
    w("-- fill in dm_page_ref on its first run.")
    w("--")
    w("-- NOTE: this deliberately does NOT read aop_mkt. An earlier draft")
    w("-- set dm_page_ref here with a sub-select against aop_mkt.dm_pages,")
    w("-- which aborts the whole file with #1146 on any machine where that")
    w("-- database is absent or ungranted -- taking the keyword seeding")
    w("-- below down with it. The collector resolves the link itself, so")
    w("-- the cross-database reference bought nothing and cost the rest of")
    w("-- the file.")
    for sbu, slug, name, co, page in OWN:
        if not page:
            continue
        w(f"UPDATE sl_channel c JOIN sl_brand b ON b.id = c.brand_id")
        w(f"   SET c.access = 'OWNED', c.verified = 1, c.handle = {q(page)}")
        w(f" WHERE b.slug = {q(slug)} AND c.platform = 'FACEBOOK';")
    w("")

    # -- keywords
    w("-- ---------- listening keywords ----------")
    w("-- Seeded from brand names. Bangla spellings and the misspellings")
    w("-- people actually type have to be added by someone who knows them;")
    w("-- the Keywords screen takes them.")
    w("INSERT IGNORE INTO sl_keyword (brand_id, term, lang)")
    w("SELECT id, name, 'en' FROM sl_brand WHERE status = 'ACTIVE';")
    w("")

    # -- data-quality notes
    w("-- ---------- what the workbook could not answer ----------")
    for label, why in NOT_A_BRAND.items():
        w(f"-- {label}: {why}")
    w("--")
    w("-- Competitors with no confirmed legal entity (seeded on the sales")
    w("-- team's label alone, company left blank on purpose):")
    blank = sorted(s for s, (n, co, _) in rivals.items() if not co)
    w("--   " + ", ".join(blank))
    w("")

    OUT.write_text("\n".join(L) + "\n", encoding="utf-8")
    print(f"wrote {OUT}")
    print(f"  markets      {len(MARKETS)}")
    print(f"  own brands   {len(OWN)}")
    print(f"  competitors  {len(rivals)}")
    print(f"  brand/market {len(uniq)}")
    print(f"  channels     {(len(OWN) + len(rivals)) * len(PLATFORMS)}")


if __name__ == "__main__":
    main()
