#!/usr/bin/env python3
"""Generic passphrase word-list builder for oe-module-openpgp.

Licence gate, frequency floor, tie-safe capping, category filters (WordNet for
en-US; suspect patterns for nb/ru when no allowlisted wordnet exists).
"""

from __future__ import annotations

import argparse
import csv
import json
import math
import random
import re
import sys
import unicodedata
from collections import Counter, defaultdict
from pathlib import Path

from wordnet_en import load_category_blocklist

ROOT = Path(__file__).resolve().parents[1]
PIPELINE = Path(__file__).resolve().parent
LANG_DIR = PIPELINE / "languages"
FILTER_DIR = PIPELINE / "filters"
CACHE = PIPELINE / "cache"
MIN_WORDS = 5793
WORDS_PER_PASSPHRASE = 4
STRESS_MARKS = "\u0301\u0300"  # acute, grave

LICENCE_ALLOWLIST = frozenset(
    {
        "CC BY 3.0",
        "CC BY 3.0 US",
        "CC BY 4.0",
        "CC BY-SA 4.0",
        "GPL-2.0",
        "GPL-3.0",
        "LGPL-2.1",
        "LGPL-3.0",
        "MPL-2.0",
        "BSD-2-Clause",
        "BSD-3-Clause",
        "MIT",
        "Princeton WordNet",
    }
)


def nfc(s: str) -> str:
    return unicodedata.normalize("NFC", s)


def load_config(code: str) -> dict:
    path = LANG_DIR / f"{code}.json"
    if not path.is_file():
        raise SystemExit(f"missing config: {path}")
    return json.loads(path.read_text(encoding="utf-8"))


def assert_licences(cfg: dict) -> None:
    sources = [cfg.get("source") or {}]
    if cfg.get("frequency"):
        sources.append(cfg["frequency"])
    for extra in cfg.get("extra_sources") or []:
        sources.append(extra)
    for src in sources:
        lic = (src.get("licence") or "").strip()
        if not lic:
            raise SystemExit(f"missing licence on source {src.get('name')!r}")
        if lic not in LICENCE_ALLOWLIST:
            raise SystemExit(
                f"licence not allowlisted: {lic!r} (source={src.get('name')!r}). "
                f"Allowed: {sorted(LICENCE_ALLOWLIST)}"
            )


def load_pair_file(path: Path) -> list[list[str]]:
    if not path.is_file():
        return []
    pairs: list[list[str]] = []
    for line in path.read_text(encoding="utf-8").splitlines():
        line = line.strip()
        if not line or line.startswith("#"):
            continue
        parts = [nfc(p.lower()) for p in line.split()]
        if len(parts) >= 2:
            pairs.append(parts)
    return pairs


def load_word_set(path: Path) -> set[str]:
    if not path.is_file():
        return set()
    out: set[str] = set()
    for line in path.read_text(encoding="utf-8").splitlines():
        line = line.strip()
        if not line or line.startswith("#"):
            continue
        out.add(nfc(line.lower().split()[0]))
    return out


def load_semantic_tsv(path: Path) -> dict[str, tuple[str, str]]:
    """Load word\tcategory\treason TSV → word -> (category, reason)."""
    if not path.is_file():
        return {}
    out: dict[str, tuple[str, str]] = {}
    for line in path.read_text(encoding="utf-8").splitlines():
        line = line.strip()
        if not line or line.startswith("#"):
            continue
        parts = line.split("\t")
        if len(parts) < 2:
            continue
        word = nfc(parts[0].lower())
        cat = parts[1].strip()
        reason = parts[2].strip() if len(parts) > 2 else cat
        if word and cat:
            out[word] = (cat, reason)
    return out


def load_semantic_block(path: Path) -> dict[str, tuple[str, str]]:
    """Blocked words only (excludes category "ok")."""
    return {w: v for w, v in load_semantic_tsv(path).items() if v[0] != "ok"}


def load_semantic_cache(lang: str) -> dict[str, tuple[str, str]]:
    """Full classification cache: category "ok" = passed; else blocked."""
    return load_semantic_tsv(ROOT / f"{lang}.semantic-cache.tsv")


def sync_semantic_block_from_cache(lang: str, cache: dict[str, tuple[str, str]]) -> None:
    """Rewrite <lang>.semantic-block.tsv from cache entries that are not ok."""
    header = [
        f"# {lang} semantic-block — derived from {lang}.semantic-cache.tsv",
        "# word\tcategory\treason",
    ]
    lines = header + [
        f"{w}\t{c}\t{r}"
        for w, (c, r) in sorted(cache.items())
        if c != "ok"
    ]
    (ROOT / f"{lang}.semantic-block.tsv").write_text(
        "\n".join(lines) + "\n", encoding="utf-8"
    )


def semantic_blocked_set(lang: str) -> dict[str, tuple[str, str]]:
    """Union of cache blocks and legacy semantic-block.tsv."""
    cache = load_semantic_cache(lang)
    block = load_semantic_block(ROOT / f"{lang}.semantic-block.tsv")
    out = dict(block)
    for w, (c, r) in cache.items():
        if c != "ok":
            out[w] = (c, r)
    return out


def load_patterns(path: Path) -> list[re.Pattern[str]]:
    if not path.is_file():
        return []
    return [
        re.compile(line.strip(), re.IGNORECASE | re.UNICODE)
        for line in path.read_text(encoding="utf-8").splitlines()
        if line.strip() and not line.startswith("#")
    ]


def load_frequency(path: Path) -> dict[str, int]:
    if not path.is_file():
        raise SystemExit(f"frequency file missing: {path}")
    freq: dict[str, int] = {}
    for line in path.read_text(encoding="utf-8").splitlines():
        line = line.strip()
        if not line or line.startswith("#"):
            continue
        if "\t" in line:
            parts = line.split("\t")
            try:
                count = int(parts[0])
                w = nfc(parts[1].lower())
            except (ValueError, IndexError):
                try:
                    w = nfc(parts[0].lower())
                    count = int(parts[1])
                except (ValueError, IndexError):
                    continue
        else:
            parts = line.split()
            if len(parts) < 2:
                continue
            w = nfc(parts[0].lower())
            try:
                count = int(parts[1])
            except ValueError:
                continue
        freq[w] = freq.get(w, 0) + count
    return freq


def merge_frequency(paths: list[Path]) -> tuple[dict[str, int], int]:
    """Merge frequency files; return (word->count, total_token_mass)."""
    freq: dict[str, int] = {}
    for p in paths:
        part = load_frequency(p)
        for w, c in part.items():
            freq[w] = freq.get(w, 0) + c
    return freq, sum(freq.values())


def category_hit(word: str, cats: dict[str, set[str]]) -> str | None:
    for cat, ws in cats.items():
        if word in ws:
            return cat
    return None


def drop_homophones(
    scored: list[tuple[int, str]], pairs: list[list[str]]
) -> tuple[list[tuple[int, str]], list[str]]:
    cand_set = {w for _, w in scored}
    drop: set[str] = set()
    removed: list[str] = []
    for pair in pairs:
        present = [w for w in pair if w in cand_set]
        if len(present) >= 2:
            for w in present:
                if w not in drop:
                    drop.add(w)
                    removed.append(f"{w}\thomophone_or_minimal_pair")
    return [(f, w) for f, w in scored if w not in drop], removed


def write_status(code: str, status: str) -> None:
    path = ROOT / f"{code}.status"
    if path.is_file():
        return
    path.write_text(f"status: {status}\n", encoding="utf-8")


def bits_at_four(n: int) -> float:
    return 0.0 if n <= 0 else WORDS_PER_PASSPHRASE * math.log2(n)


def require_frequency(
    words: list[str], freq: dict[str, int], removed: list[str]
) -> list[tuple[int, str]]:
    out: list[tuple[int, str]] = []
    for w in words:
        if w not in freq:
            removed.append(f"{w}\tno_frequency_rank")
            continue
        out.append((freq[w], w))
    return out


def apply_frequency_floor(
    scored: list[tuple[int, str]], min_count: int, removed: list[str]
) -> list[tuple[int, str]]:
    kept: list[tuple[int, str]] = []
    for f, w in scored:
        if f < min_count:
            removed.append(f"{w}\tfrequency_floor")
            continue
        kept.append((f, w))
    return kept


def cap_tie_safe(
    scored: list[tuple[int, str]], max_words: int | None, removed: list[str]
) -> list[tuple[int, str]]:
    """Cap without alphabetical tie-breaking at the boundary.

    Sort by frequency descending only (stable by input order for equal freqs).
    If the cut falls inside a frequency-tie block, drop the whole block.
    """
    scored = sorted(scored, key=lambda t: -t[0])
    seen: set[str] = set()
    uniq: list[tuple[int, str]] = []
    for f, w in scored:
        if w in seen:
            removed.append(f"{w}\tduplicate")
            continue
        seen.add(w)
        uniq.append((f, w))
    if max_words is None or len(uniq) <= max_words:
        return uniq
    boundary_freq = uniq[max_words - 1][0]
    above = [x for x in uniq if x[0] > boundary_freq]
    at = [x for x in uniq if x[0] == boundary_freq]
    if len(above) + len(at) <= max_words:
        return above + at
    # Cap inside tie block → exclude entire block
    for f, w in at:
        removed.append(f"{w}\ttie_block_excluded")
    for f, w in uniq:
        if f < boundary_freq:
            removed.append(f"{w}\tcapped_above_tie")
    return above


def choose_floor(
    scored: list[tuple[int, str]], candidates: list[int], need: int = MIN_WORDS
) -> int:
    """Pick the highest floor in candidates that still leaves >= need words."""
    scored_sorted = sorted(scored, key=lambda t: -t[0])
    best = candidates[0]
    for floor in sorted(candidates):
        n = sum(1 for f, _ in scored_sorted if f >= floor)
        if n >= need:
            best = floor
    return best


# ---------------------------------------------------------------------------
# Suspect patterns (nb / ru) when no allowlisted wordnet exists
# ---------------------------------------------------------------------------

NB_SUSPECT_SUFFIX = re.compile(
    r"(?:isme|mani|ose|itt|ittisk|olog|iker|aner|enser|eser|iner|lander|"
    r"krig|vold|bombe|narkot|sodomi|bifil|playboy)$"
)
NB_NATIONAL = re.compile(
    r"(?:irak|kines|egypt|tyrk|svensk|dansk|tysk|engelsk|fransk|amerikansk|"
    r"russisk|polsk|spansk|italiensk|japansk|indisk|arabisk|jødisk|muslimsk|"
    r"kristen|kristelig|hinduisk|buddhist|panamansk|mandingo|slovakisk)"
)
NB_MEDICAL = re.compile(
    r"(?:sykdom|kreft|virus|bakter|sykehus|diaré|urin|abort|suicid|selvmord|"
    r"insest|incest|østrogen|klumpfot|petidin|rusgift|napalm|sodomi|"
    r"vold|bombe|mord|drap|narkot|terror)"
)
RU_SUSPECT_SUFFIX = re.compile(
    r"(?:изм|ость|ит|оз|ома|инит|ец)$"
)
RU_NATIONAL = re.compile(
    r"(?:русск|украин|немец|франц|англ|америк|китай|япон|араб|евре|мусульм|"
    r"христиан|будд|индус|поляк|чех|швед|норвеж|ирак|египт)"
)
RU_MEDICAL = re.compile(
    r"(?:болезн|опухол|вирус|бакте|спид|диагноз|пациент|больниц|медиц|рецепт|"
    r"доза|кров|моч|диар|рвот|лихорад|анус|пенис|вагин|аборт|эпилеп|психоз|"
    r"шизофр|депресс|самоубий|передоз|аллерг|астм|диабет|инсулин|инфаркт|"
    r"пневмон|туберкул|хирург|ампут|инцест|цинга|атропин|бромид|гашиш|"
    r"нагноени|золотух|госпитал|похмел|гробик|свищ|дыба|полип|анемия)"
)


def write_suspect_list(code: str, words: list[str], path: Path) -> None:
    lines = [
        f"# Suspect list for {code} — no allowlisted wordnet/semantic lexicon used.",
        "# Patterns: nationality/ethnicity/religion, medical/pharma suffixes,",
        "# -isme/-mani/-ose (nb) or -изм/-ит/-оз (ru). Review before approving.",
        "",
    ]
    lines.extend(sorted(words))
    path.write_text("\n".join(lines) + "\n", encoding="utf-8")
    print(f"wrote_suspect={path} count={len(words)}")


# ---------------------------------------------------------------------------
# en-US
# ---------------------------------------------------------------------------

EN_DERIV_RE = re.compile(
    r"(?:able|ible|ably|ibly|ant|ent|ance|ence|ancy|ency)$"
)
# Shared -our words that are not British colour/favour variants.
EN_OUR_KEEP = frozenset(
    {
        "hour",
        "flour",
        "sour",
        "tour",
        "pour",
        "four",
        "your",
        "scour",
        "velour",
        "detour",
        "contour",
        "paramour",
        "troubadour",
    }
)


def load_wordnet_noun_lemmas(
    dict_dir: Path, word_re: re.Pattern[str]
) -> tuple[set[str], set[str]]:
    """Noun lemmas from data.noun plus proper-noun set (capitalized or @i instance).

    Returns (common_lemmas, proper_nouns). Proper nouns are lowercase forms of
    lemmas that are capitalized in WordNet or belong to an instance-hyponym
    synset (people, places, brands, named events).
    """
    data = dict_dir / "data.noun"
    lemmas: set[str] = set()
    proper: set[str] = set()
    for line in data.read_text(encoding="utf-8", errors="replace").splitlines():
        if not line or line.startswith(" "):
            continue
        left = line.split("|", 1)[0].split()
        if len(left) < 4:
            continue
        try:
            w_cnt = int(left[3], 16)
        except ValueError:
            continue
        idx = 4
        raw_lemmas: list[str] = []
        for _ in range(w_cnt):
            if idx >= len(left):
                break
            raw_lemmas.append(left[idx].replace("_", " "))
            idx += 2
        try:
            p_cnt = int(left[idx])
        except (ValueError, IndexError):
            p_cnt = 0
        idx += 1
        is_instance = False
        for _ in range(p_cnt):
            if idx + 3 >= len(left):
                break
            if left[idx] == "@i":
                is_instance = True
            idx += 4
        for raw in raw_lemmas:
            if " " in raw or "-" in raw:
                continue
            low = nfc(raw.lower())
            if not word_re.fullmatch(low):
                continue
            lemmas.add(low)
            if is_instance or any(ch.isupper() for ch in raw):
                proper.add(low)
    return lemmas - proper, proper


def load_noun_exc_plurals(dict_dir: Path) -> set[str]:
    path = dict_dir / "noun.exc"
    plurals: set[str] = set()
    if not path.is_file():
        return plurals
    for line in path.read_text(encoding="utf-8", errors="replace").splitlines():
        parts = line.split()
        if len(parts) >= 2:
            plurals.add(nfc(parts[0].lower()))
    return plurals


def en_plural_ambiguous(word: str, lemmas: set[str], exc_plurals: set[str]) -> bool:
    """Exclude -s forms that are plural-only or ambiguous with a plural."""
    if not word.endswith("s"):
        return False
    if word in exc_plurals:
        return True
    stem = word[:-1]
    if stem in lemmas:
        return True
    if word.endswith("es") and word[:-2] in lemmas:
        return True
    if word.endswith("ies") and (word[:-3] + "y") in lemmas:
        return True
    return False


_BRITISH_SPELLINGS: set[str] | None = None


def load_british_spellings() -> set[str]:
    """UK forms from filters/british-spellings-en.txt (british\\tamerican)."""
    global _BRITISH_SPELLINGS
    if _BRITISH_SPELLINGS is not None:
        return _BRITISH_SPELLINGS
    path = FILTER_DIR / "british-spellings-en.txt"
    out: set[str] = set()
    if path.is_file():
        for line in path.read_text(encoding="utf-8").splitlines():
            line = line.strip()
            if not line or line.startswith("#"):
                continue
            parts = line.split()
            if parts:
                out.add(nfc(parts[0].lower()))
    _BRITISH_SPELLINGS = out
    return out


def en_british_spelling(word: str, lemmas: set[str]) -> str | None:
    """British spelling: explicit UK/US list first, then suffix heuristics."""
    if word in load_british_spellings():
        return "british_spelling"
    if word.endswith("our") and word not in EN_OUR_KEEP:
        us = word[:-3] + "or"
        if us in lemmas:
            return "british_our"
        # colour/favour-style even if US twin filtered elsewhere
        if len(word) >= 6 and word[-4] not in "aeiou":
            return "british_our"
    for suf, us_suf, tag in (
        ("tre", "ter", "british_re"),
        ("bre", "ber", "british_re"),
        ("cre", "cer", "british_re"),
        ("ise", "ize", "british_ise"),
        ("isation", "ization", "british_isation"),
    ):
        if word.endswith(suf):
            us = word[: -len(suf)] + us_suf
            if us in lemmas:
                return tag
    if word.endswith("ogue"):
        us = word[:-2]  # catalogue → catalog
        if us in lemmas:
            return "british_ogue"
    return None




def load_wordnet_verb_lemmas(dict_dir: Path) -> set[str]:
    """Single-token alphabetic verb lemmas from WordNet data.verb."""
    data = dict_dir / "data.verb"
    verbs: set[str] = set()
    word_re = re.compile(r"^[a-z]{2,9}$")
    for line in data.read_text(encoding="utf-8", errors="replace").splitlines():
        if not line or line.startswith(" "):
            continue
        left = line.split("|", 1)[0].split()
        if len(left) < 4:
            continue
        try:
            w_cnt = int(left[3], 16)
        except ValueError:
            continue
        idx = 4
        for _ in range(w_cnt):
            if idx >= len(left):
                break
            w = left[idx].replace("_", " ").lower()
            idx += 2
            if " " in w or "-" in w:
                continue
            if word_re.fullmatch(w):
                verbs.add(nfc(w))
    return verbs


def en_gerund_of_verb(word: str, verbs: set[str]) -> bool:
    """True if word looks like a gerund/verbal noun of a known WordNet verb."""
    if not word.endswith("ing") or len(word) < 5:
        return False
    stem = word[:-3]
    if stem in verbs or (stem + "e") in verbs:
        return True
    if word.endswith("ying") and (stem[:-1] + "y") in verbs:
        return True
    if len(stem) >= 2 and stem[-1] == stem[-2] and stem[:-1] in verbs:
        # running -> run
        return True
    return False


def build_en_us(cfg: dict) -> tuple[list[tuple[int, str]], list[str], dict]:
    freq_paths = [Path(p).expanduser() for p in cfg["frequency"]["locals"]]
    freq, token_mass = merge_frequency(freq_paths)
    word_re = re.compile(cfg.get("word_re", r"^[a-z]{4,9}$"))
    silent_pats = load_patterns(FILTER_DIR / "silent-letters-en.txt")
    explicit = load_word_set(FILTER_DIR / "explicit-remove.txt")
    semantic = semantic_blocked_set("en-US")

    wn_dir = Path(cfg["wordnet"]["local"]).expanduser()
    wn_cats = load_category_blocklist(wn_dir)
    cat_map: dict[str, set[str]] = {k: v for k, v in wn_cats.items()}
    lemmas, proper = load_wordnet_noun_lemmas(wn_dir, word_re)
    # Full lemma set (common + proper) for plural/British counterpart checks
    all_lemmas = lemmas | proper
    exc_plurals = load_noun_exc_plurals(wn_dir)
    verbs = load_wordnet_verb_lemmas(wn_dir)

    removed: list[str] = []
    kept: list[str] = []
    seen: set[str] = set()
    proper_removed = 0
    for w in sorted(proper):
        removed.append(f"{w}\tproper_noun")
        proper_removed += 1
    for w in sorted(lemmas):
        if w in seen:
            removed.append(f"{w}\tduplicate")
            continue
        if EN_DERIV_RE.search(w):
            removed.append(f"{w}\tphone_derivational_suffix")
            continue
        if en_plural_ambiguous(w, all_lemmas, exc_plurals):
            removed.append(f"{w}\tplural_or_ambiguous_s")
            continue
        if en_gerund_of_verb(w, verbs):
            removed.append(f"{w}\tgerund_verbal_noun")
            continue
        if any(p.search(w) for p in silent_pats):
            removed.append(f"{w}\tphone_silent_letter")
            continue
        brit = en_british_spelling(w, all_lemmas)
        if brit is not None:
            removed.append(f"{w}\t{brit}")
            continue
        hit = category_hit(w, cat_map)
        if hit is not None:
            removed.append(f"{w}\tcategory_{hit}")
            continue
        if w in explicit:
            removed.append(f"{w}\texplicit_remove")
            continue
        if w in semantic:
            cat, _reason = semantic[w]
            removed.append(f"{w}\tsemantic_{cat}")
            continue
        seen.add(w)
        kept.append(w)

    pairs = load_pair_file(ROOT / "homophones-en.txt")
    pairs += load_pair_file(FILTER_DIR / "minimal-pairs-en.txt")
    scored = require_frequency(kept, freq, removed)
    scored, extra = drop_homophones(scored, pairs)
    removed.extend(extra)

    floor = choose_floor(
        scored, cfg.get("frequency_floor_candidates", [2, 3, 5, 10, 20, 50, 100])
    )
    scored = apply_frequency_floor(scored, floor, removed)
    scored = cap_tie_safe(scored, cfg.get("max_words"), removed)

    meta = {
        "ranked_in_final": len(scored),
        "frequency_floor": floor,
        "frequency_floor_opm": floor / (token_mass / 1e6) if token_mass else 0.0,
        "token_mass": token_mass,
        "wordnet_lemma_pool": len(lemmas),
        "proper_noun_excluded": proper_removed,
        "semantic_blocked": sum(1 for line in removed if "\tsemantic_" in line),
        "semantic_ethnicity": sum(
            1 for line in removed if line.endswith("\tsemantic_ethnicity")
        ),
    }
    return scored, removed, meta


# ---------------------------------------------------------------------------
# nb
# ---------------------------------------------------------------------------

NB_WORD_RE = re.compile(r"^[a-zæøå]{4,9}$")
NB_DOUBLE_RE = re.compile(r"([bcdfghjklmnpqrstvwxzæøå])\1", re.I)
NB_SK_FRONT_RE = re.compile(r"sk(?:i|y|ei|øy)")
NB_FORBIDDEN_LETTERS = frozenset("cqwxz")
NB_PHONE_DIGRAPHS = ("kj", "sj", "skj", "tj")
NB_SILENT_PREFIXES = ("hv", "hj", "gj")
NB_SILENT_SUFFIXES = ("ld", "nd", "dt", "rd")
NB_MEDIAL_DH_GH = re.compile(r"(?:dh|gh)")
NB_D_BEFORE_CONS = re.compile(r"d[bcdfghjklmnpqrstvwxzæøå]")
NB_G_BEFORE_CONS = re.compile(r"(?<!n)g[bcdfghjklmnpqrstvwxzæøå]")
NB_FOREIGN = re.compile(r"(?:ou|ee|oo|th|sh|ch)")
NB_FORBIDDEN_POS = {
    "adv", "prep", "pron", "konj", "subj", "det", "interj", "verb",
    "fork", "symb", "pref", "infmerke", "sbu",
}


def nb_phone_unsafe(word: str) -> str | None:
    """Known-spelling phone filter: silent letters + loan patterns; doubles allowed."""
    if any(ch in NB_FORBIDDEN_LETTERS for ch in word):
        return "phone_foreign_letter"
    if word.startswith("ps"):
        return "phone_initial_ps"
    if NB_FOREIGN.search(word):
        return "phone_foreign_pattern"
    if word.endswith("ing"):
        # English-style -ing on stems without Norwegian letters
        if not any(ch in word for ch in "æøå"):
            return "phone_english_ing"
    if word.startswith(NB_SILENT_PREFIXES):
        return "phone_silent_prefix"
    for suf in NB_SILENT_SUFFIXES:
        if word.endswith(suf):
            return "phone_silent_suffix"
    # Double consonants are allowed in known-spelling mode (tak/takk handled
    # via sound-alikes-nb.txt). Digraphs / sk-front / medial silent stay.
    for d in NB_PHONE_DIGRAPHS:
        if d in word:
            return "phone_digraph"
    if NB_SK_FRONT_RE.search(word):
        return "phone_sk_front"
    if NB_MEDIAL_DH_GH.search(word):
        return "phone_medial_silent"
    if NB_D_BEFORE_CONS.search(word) or NB_G_BEFORE_CONS.search(word):
        return "phone_dg_before_consonant"
    return None


def nb_is_suspect(word: str) -> bool:
    if NB_SUSPECT_SUFFIX.search(word):
        return True
    if NB_NATIONAL.search(word):
        return True
    if NB_MEDICAL.search(word):
        return True
    return False


def build_nb(cfg: dict) -> tuple[list[tuple[int, str]], list[str], dict]:
    lemma_path = Path(cfg["source"]["local"]).expanduser()
    fullform_path = Path(
        cfg["source"].get("fullforms_local", "/tmp/openpgp-wordlists/fullformsliste.txt")
    )
    freq_paths = [Path(p).expanduser() for p in cfg["frequency"]["locals"]]
    freq, token_mass = merge_frequency(freq_paths)
    explicit = load_word_set(FILTER_DIR / "explicit-remove.txt")
    semantic = semantic_blocked_set("nb")

    lemma_pos: dict[str, set[str]] = defaultdict(set)
    lemma_is_prop: dict[str, bool] = defaultdict(bool)
    lemma_has_ub_noun: dict[str, bool] = defaultdict(bool)  # form is ent ub subst
    lemma_has_ub_adj: dict[str, bool] = defaultdict(bool)  # form is adj pos ub ent
    lemma_has_komp: dict[str, bool] = defaultdict(bool)
    lemma_form_tags: dict[str, dict[str, list[list[str]]]] = defaultdict(
        lambda: defaultdict(list)
    )
    word_pos: dict[str, set[str]] = defaultdict(set)
    # form -> list of (lemma_id, tokens) for morph elsewhere checks
    form_morphs: dict[str, list[tuple[str, list[str]]]] = defaultdict(list)

    with fullform_path.open(encoding="latin-1") as f:
        next(f)
        for line in f:
            parts = line.rstrip("\n").split("\t")
            if len(parts) < 4:
                continue
            lemma_id, oppslag, tag = parts[1], parts[2].lower(), parts[3]
            tokens = tag.replace("+", " ").split()
            pos = tokens[0] if tokens else ""
            if pos.startswith("subst"):
                pos = "subst"
            elif pos.startswith("adj"):
                pos = "adj"
            elif pos.startswith("verb"):
                pos = "verb"
            elif pos.startswith("adv"):
                pos = "adv"
            elif pos.startswith("prep"):
                pos = "prep"
            lemma_pos[lemma_id].add(pos)
            word_pos[oppslag].add(pos)
            form_morphs[oppslag].append((lemma_id, tokens))
            lemma_form_tags[lemma_id][oppslag].append(tokens)
            if "prop" in tokens:
                lemma_is_prop[lemma_id] = True
            if (
                pos == "subst"
                and "appell" in tokens
                and "ent" in tokens
                and "ub" in tokens
            ):
                lemma_has_ub_noun[lemma_id] = True
            if pos == "adj" and "pos" in tokens and "ub" in tokens and "ent" in tokens:
                lemma_has_ub_adj[lemma_id] = True
            if pos == "adj" and ("komp" in tokens or "sup" in tokens):
                lemma_has_komp[lemma_id] = True

    removed: list[str] = []
    kept: list[str] = []
    suspects: list[str] = []
    seen: set[str] = set()

    with lemma_path.open(encoding="latin-1") as f:
        next(f)
        for line in f:
            parts = line.rstrip("\n").split("\t")
            if len(parts) < 3:
                continue
            lemma_id, grunn = parts[1], parts[2].lower()
            if lemma_is_prop[lemma_id]:
                removed.append(f"{grunn}\tproper_noun")
                continue
            poses = lemma_pos.get(lemma_id, set())
            if "adv" in poses or "adv" in word_pos.get(grunn, set()):
                removed.append(f"{grunn}\tpos_adverb")
                continue
            # Base-form only: lemma string must itself be indefinite singular
            tags_here = lemma_form_tags.get(lemma_id, {}).get(grunn, [])
            is_ub_noun = any(
                t
                and t[0].startswith("subst")
                and "appell" in t
                and "ent" in t
                and "ub" in t
                for t in tags_here
            )
            is_ub_adj = any(
                t
                and t[0].startswith("adj")
                and "pos" in t
                and "ub" in t
                and "ent" in t
                for t in tags_here
            )
            # Reject definite-only lemma entries (sekstiden)
            only_definite = tags_here and all(
                ("be" in t and "ub" not in t) or ("fl" in t and "ub" not in t)
                for t in tags_here
            )
            if only_definite:
                removed.append(f"{grunn}\tpos_definite_or_inflected")
                continue
            # Reject forms that are adj plural/definite of another lemma
            # (kvasse = adj fl/be of kvass), even when also a separate ub noun.
            # Subst fl/be homographs of a distinct ub noun lemma are kept.
            adj_inflected_elsewhere = False
            for other_id, tokens in form_morphs.get(grunn, []):
                if other_id == lemma_id:
                    continue
                if tokens and tokens[0].startswith("adj") and (
                    "fl" in tokens or "be" in tokens
                ):
                    adj_inflected_elsewhere = True
                    break
            if adj_inflected_elsewhere:
                removed.append(f"{grunn}\tpos_inflected_elsewhere")
                continue
            # Also reject when this string is only a subst fl/be of another
            # lemma and is not itself an ub noun/adj base for *this* lemma.
            subst_inflected_elsewhere = False
            for other_id, tokens in form_morphs.get(grunn, []):
                if other_id == lemma_id:
                    continue
                if tokens and tokens[0].startswith("subst") and (
                    "fl" in tokens or "be" in tokens
                ):
                    subst_inflected_elsewhere = True
                    break
            if subst_inflected_elsewhere and not (is_ub_noun or is_ub_adj):
                removed.append(f"{grunn}\tpos_inflected_elsewhere")
                continue

            is_noun = is_ub_noun and poses <= {"subst"}
            # Adjectives: require ub ent base + comparative paradigm (exclude
            # intensifiers like veldig that lack komp/sup → adverbial use)
            is_adj = (
                is_ub_adj
                and poses <= {"adj"}
                and lemma_has_komp[lemma_id]
            )
            if not (is_noun or is_adj):
                if is_ub_adj and poses <= {"adj"} and not lemma_has_komp[lemma_id]:
                    removed.append(f"{grunn}\tpos_adv_like_adj")
                else:
                    removed.append(f"{grunn}\tpos_rejected")
                continue
            other = word_pos.get(grunn, set())
            if other & NB_FORBIDDEN_POS:
                removed.append(f"{grunn}\tpos_also_function")
                continue
            if grunn.startswith("-") or not NB_WORD_RE.match(grunn):
                removed.append(f"{grunn}\tlength_or_charset")
                continue
            if grunn.endswith(("ende", "ande")) and grunn not in {"hende", "lande", "bande"}:
                removed.append(f"{grunn}\tpos_participle_adj")
                continue
            phone = nb_phone_unsafe(grunn)
            if phone is not None:
                removed.append(f"{grunn}\t{phone}")
                continue
            if grunn in explicit:
                removed.append(f"{grunn}\texplicit_remove")
                continue
            if nb_is_suspect(grunn):
                suspects.append(grunn)
                removed.append(f"{grunn}\tsuspect_category")
                continue
            g = nfc(grunn)
            if g in semantic:
                cat, _reason = semantic[g]
                removed.append(f"{g}\tsemantic_{cat}")
                continue
            if g in seen:
                removed.append(f"{g}\tduplicate")
                continue
            seen.add(g)
            kept.append(g)

    write_suspect_list(cfg["code"], suspects, ROOT / f"{cfg['code']}.suspect.txt")

    pairs = load_pair_file(ROOT / "homophones-nb.txt")
    pairs += load_pair_file(ROOT / "tonal-pairs-nb.txt")
    pairs += load_pair_file(FILTER_DIR / "sound-alikes-nb.txt")
    scored = require_frequency(kept, freq, removed)
    scored, extra = drop_homophones(scored, pairs)
    removed.extend(extra)

    nb_need = int(cfg.get("min_words_for_floor", 6500))
    floor = choose_floor(
        scored,
        cfg.get(
            "frequency_floor_candidates",
            [5, 6, 7, 8, 10, 15, 20, 25, 30, 40, 50, 75, 100],
        ),
        need=nb_need,
    )
    scored = apply_frequency_floor(scored, floor, removed)
    scored = cap_tie_safe(scored, cfg.get("max_words"), removed)
    meta = {
        "ranked_in_final": len(scored),
        "frequency_floor": floor,
        "frequency_floor_opm": floor / (token_mass / 1e6) if token_mass else 0.0,
        "token_mass": token_mass,
        "suspect_count": len(suspects),
        "semantic_blocked": sum(1 for line in removed if "\tsemantic_" in line),
        "mode": "known_spelling",
        "min_words_for_floor": nb_need,
    }
    return scored, removed, meta


# ---------------------------------------------------------------------------
# ru — known-spelling mode
# ---------------------------------------------------------------------------

RU_WORD_RE = re.compile(r"^[а-я]{4,9}$")


def ru_strip_stress(form: str) -> str:
    for m in STRESS_MARKS:
        form = form.replace(m, "")
    return form


def ru_is_suspect(word: str) -> bool:
    if RU_SUSPECT_SUFFIX.search(word):
        return True
    if RU_NATIONAL.search(word):
        return True
    if RU_MEDICAL.search(word):
        return True
    return False


def build_ru(cfg: dict) -> tuple[list[tuple[int, str]], list[str], dict]:
    forms_path = Path(cfg["source"]["local"]).expanduser()
    lex_path = Path(cfg["source"]["lexemes_local"]).expanduser()
    freq_paths = [Path(p).expanduser() for p in cfg["frequency"]["locals"]]
    freq, token_mass = merge_frequency(freq_paths)
    explicit = load_word_set(FILTER_DIR / "explicit-remove.txt")
    semantic = semantic_blocked_set("ru")

    lexemes: dict[str, dict[str, str]] = {}
    with lex_path.open(encoding="utf-8") as f:
        for row in csv.DictReader(f):
            lexemes[row["lexeme_id"]] = row

    removed: list[str] = []
    kept: list[str] = []
    suspects: list[str] = []
    seen: set[str] = set()

    with forms_path.open(encoding="utf-8") as f:
        for row in csv.DictReader(f):
            if row["cell"] != "nom.sg":
                continue
            meta_l = lexemes.get(row["lexeme"], {})
            anim = (meta_l.get("animacy") or "").strip()
            if anim == "animate":
                removed.append(f"{ru_strip_stress(row['orth_form']).lower()}\tpos_animate")
                continue
            form = nfc(row["orth_form"])
            if "ё" in form.lower() or "Ё" in form:
                removed.append(f"{ru_strip_stress(form).lower()}\tphone_yo")
                continue
            plain = nfc(ru_strip_stress(form).lower())
            label = nfc(ru_strip_stress((meta_l.get("label") or "")).lower())
            # Lemma forms only: nom.sg must match lexeme label
            if label and plain != label:
                removed.append(f"{plain}\tnon_lemma_form")
                continue
            if not RU_WORD_RE.match(plain):
                removed.append(f"{plain}\tlength_or_charset")
                continue
            if plain in explicit:
                removed.append(f"{plain}\texplicit_remove")
                continue
            if ru_is_suspect(plain):
                suspects.append(plain)
                removed.append(f"{plain}\tsuspect_category")
                continue
            if plain in semantic:
                cat, _reason = semantic[plain]
                removed.append(f"{plain}\tsemantic_{cat}")
                continue
            if plain in seen:
                removed.append(f"{plain}\tduplicate")
                continue
            seen.add(plain)
            kept.append(plain)

    write_suspect_list(cfg["code"], suspects, ROOT / f"{cfg['code']}.suspect.txt")

    pairs = load_pair_file(FILTER_DIR / "sound-alikes-ru.txt")
    pairs += load_pair_file(FILTER_DIR / "homophones-ru.txt")
    scored = require_frequency(kept, freq, removed)
    scored, extra = drop_homophones(scored, pairs)
    removed.extend(extra)

    floor = choose_floor(scored, cfg.get("frequency_floor_candidates", [5, 10, 20, 50, 100]))
    scored = apply_frequency_floor(scored, floor, removed)
    scored = cap_tie_safe(scored, cfg.get("max_words"), removed)
    meta = {
        "ranked_in_final": len(scored),
        "frequency_floor": floor,
        "frequency_floor_opm": floor / (token_mass / 1e6) if token_mass else 0.0,
        "token_mass": token_mass,
        "suspect_count": len(suspects),
        "semantic_blocked": sum(1 for line in removed if "\tsemantic_" in line),
        "mode": "known_spelling",
    }
    return scored, removed, meta


BUILDERS = {
    "en-US": build_en_us,
    "nb": build_nb,
    "ru": build_ru,
}


def apply_semantic_cache_pass(
    code: str,
    scored: list[tuple[int, str]],
    removed: list[str],
    meta: dict,
) -> tuple[list[tuple[int, str]], list[str], dict]:
    """Drop cache-blocked words; record uncached candidates for classification.

    Build does not call a model. Uncached survivors are listed in
    <lang>.semantic-pending.txt; the agent classifies them into the cache and
    re-runs the build. newly_classified is filled when pending was empty and
    cache grew since the prior block sync (reported by the agent).
    """
    cache = load_semantic_cache(code)
    pending: list[str] = []
    kept: list[tuple[int, str]] = []
    for f, w in scored:
        if w in cache:
            cat, reason = cache[w]
            if cat != "ok":
                removed.append(f"{w}\tsemantic_{cat}")
                continue
            kept.append((f, w))
            continue
        pending.append(w)
        # Hold out of written list until classified into the cache.
    pending_path = ROOT / f"{code}.semantic-pending.txt"
    if pending:
        pending_path.write_text("\n".join(pending) + "\n", encoding="utf-8")
    elif pending_path.is_file():
        pending_path.unlink()
    meta["semantic_pending"] = len(pending)
    meta["semantic_cache_size"] = len(cache)
    meta["newly_classified"] = meta.get("newly_classified", 0)
    return kept, removed, meta


def write_outputs(
    code: str,
    scored: list[tuple[int, str]],
    removed: list[str],
    cfg: dict,
    meta: dict,
) -> None:
    words = [nfc(w) for _, w in scored]
    ranks = {w: f for f, w in scored}
    (ROOT / f"{code}.candidate.txt").write_text("\n".join(words) + "\n", encoding="utf-8")
    (ROOT / f"{code}.ranks.txt").write_text(
        "\n".join(f"{w}\t{ranks[w]}" for w in words) + "\n", encoding="utf-8"
    )
    seen_r: set[str] = set()
    rem_lines = []
    for line in removed:
        if line not in seen_r:
            seen_r.add(line)
            rem_lines.append(line)
    (ROOT / f"removed-{code}.log").write_text("\n".join(rem_lines) + "\n", encoding="utf-8")
    write_status(code, "candidate")

    n = len(words)
    ranked = meta.get("ranked_in_final", n)
    floor = meta.get("frequency_floor", 0)
    opm = meta.get("frequency_floor_opm", 0.0)
    print(f"lang={code}")
    print(f"count={n}")
    print(f"ranked_in_final={ranked}")
    print(f"ranked_coverage={100.0 if n and ranked == n else 0.0:.1f}%")
    print(f"frequency_floor={floor}")
    print(f"frequency_floor_opm={opm:.4f}")
    print(f"bits@4={bits_at_four(n):.2f}")
    print(f"status=candidate")
    print(f"offered={'yes' if n >= MIN_WORDS else 'not offered (<5793)'}")
    print(f"source={cfg['source'].get('name', '')}")
    print(f"licence={cfg['source'].get('licence', '')}")
    if cfg.get("frequency"):
        print(f"frequency={cfg['frequency'].get('name', '')}")
        print(f"frequency_licence={cfg['frequency'].get('licence', '')}")
    if "suspect_count" in meta:
        print(f"suspect_excluded={meta['suspect_count']}")
    if "proper_noun_excluded" in meta:
        print(f"proper_noun_excluded={meta['proper_noun_excluded']}")
    if "semantic_ethnicity" in meta:
        print(f"semantic_ethnicity={meta['semantic_ethnicity']}")
    if "wordnet_lemma_pool" in meta:
        print(f"wordnet_lemma_pool={meta['wordnet_lemma_pool']}")
    if "mode" in meta:
        print(f"mode={meta['mode']}")
    if "min_words_for_floor" in meta:
        print(f"min_words_for_floor={meta['min_words_for_floor']}")
    if "semantic_pending" in meta:
        print(f"semantic_pending={meta['semantic_pending']}")
    if "newly_classified" in meta:
        print(f"newly_classified={meta['newly_classified']}")
    reasons = Counter(line.split("\t", 1)[1] for line in rem_lines if "\t" in line)
    print("REMOVED_REASONS:")
    for k, v in reasons.most_common(25):
        print(f"  {v}\t{k}")


def print_review_samples(code: str, seed: int = 20261202) -> None:
    ranks_path = ROOT / f"{code}.ranks.txt"
    if not ranks_path.is_file():
        print(f"[{code}] no ranks file")
        return
    rows: list[tuple[str, int]] = []
    for line in ranks_path.read_text(encoding="utf-8").splitlines():
        if not line.strip():
            continue
        w, c = line.split("\t", 1)
        rows.append((w, int(c)))
    lowest = rows[-100:] if len(rows) >= 100 else rows[:]
    rng = random.Random(seed + hash(code) % 10007)
    sample = rng.sample(rows, min(100, len(rows)))
    print(f"\n======== {code} random sample (n={len(sample)}) ========")
    print(" ".join(w for w, _ in sample))
    print(f"\n======== {code} lowest-frequency 100 ========")
    print(" ".join(f"{w}({c})" for w, c in lowest))


def scaffold_report() -> None:
    rows = []
    for path in sorted(LANG_DIR.glob("*.json")):
        code = path.stem
        cfg = json.loads(path.read_text(encoding="utf-8"))
        status_path = ROOT / f"{code}.status"
        status = "missing"
        if status_path.is_file():
            for line in status_path.read_text(encoding="utf-8").splitlines():
                if line.startswith("status:"):
                    status = line.split(":", 1)[1].strip()
        cand = ROOT / f"{code}.candidate.txt"
        ranks = ROOT / f"{code}.ranks.txt"
        n = ranked = 0
        floor = "-"
        opm = "-"
        if cand.is_file():
            words = [w for w in cand.read_text(encoding="utf-8").splitlines() if w.strip()]
            n = len(words)
            if ranks.is_file():
                ranked = sum(
                    1 for line in ranks.read_text(encoding="utf-8").splitlines() if line.strip()
                )
                # recover floor from lowest rank if present in a sidecar note — skip
        if n == 0:
            final_status = status if status != "missing" else "pipeline only"
        elif n < MIN_WORDS:
            final_status = "not offered"
        else:
            final_status = status
        cov = f"{(100.0 * ranked / n):.0f}%" if n else "-"
        rows.append(
            (
                code,
                (cfg["source"].get("name") or "")[:34],
                (cfg["source"].get("licence") or "")[:14],
                n,
                ranked,
                cov,
                f"{bits_at_four(n):.2f}" if n else "-",
                final_status,
            )
        )
    hdr = (
        f"{'language':<10} {'source':<34} {'licence':<14} {'count':>7} "
        f"{'ranked':>7} {'cov':>5} {'bits@4':>8} {'status'}"
    )
    print(hdr)
    print("-" * len(hdr))
    for r in rows:
        print(
            f"{r[0]:<10} {r[1]:<34} {r[2]:<14} {r[3]:>7} {r[4]:>7} {r[5]:>5} {r[6]:>8} {r[7]}"
        )


def main() -> None:
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("--lang")
    ap.add_argument("--report", action="store_true")
    ap.add_argument("--samples", action="store_true")
    args = ap.parse_args()
    if args.report:
        scaffold_report()
        return
    if args.samples:
        for code in ("en-US", "nb", "ru"):
            print_review_samples(code)
        return
    if not args.lang:
        ap.error("--lang, --report, or --samples required")
    code = args.lang
    cfg = load_config(code)
    assert_licences(cfg)
    builder = BUILDERS.get(code)
    if builder is None:
        write_status(code, "candidate")
        print(f"lang={code} status=pipeline only")
        return
    scored, removed, meta = builder(cfg)
    scored, removed, meta = apply_semantic_cache_pass(code, scored, removed, meta)
    write_outputs(code, scored, removed, cfg, meta)


if __name__ == "__main__":
    main()
