"""Princeton WordNet 3.1 category extraction for English passphrase filtering.

Licence: Princeton WordNet (permissive; see SOURCES.txt). Lexicographer file
numbers follow lexnames(5WN).
"""

from __future__ import annotations

import re
from collections import defaultdict
from pathlib import Path

# lexnames(5WN) noun files we care about
LEX_BODY = 8
LEX_PERSON = 18
LEX_STATE = 26
LEX_ACT = 4
LEX_ARTIFACT = 6
LEX_FEELING = 12
LEX_GROUP = 14
LEX_EVENT = 11

WORD_RE = re.compile(r"^[a-z]+$")


def _parse_data_noun(
    path: Path,
) -> tuple[dict[int, set[str]], dict[int, list[int]], dict[int, list[str]]]:
    """Return (lexfile->lemmas, synset_offset->hypernym_offsets, offset->lemmas)."""
    by_lex: dict[int, set[str]] = defaultdict(set)
    hypers: dict[int, list[int]] = {}
    off_lemmas: dict[int, list[str]] = {}
    for line in path.read_text(encoding="utf-8", errors="replace").splitlines():
        if not line or line.startswith(" "):
            continue
        left = line.split("|", 1)[0]
        parts = left.split()
        if len(parts) < 4:
            continue
        try:
            offset = int(parts[0])
            lex_fn = int(parts[1])
            w_cnt = int(parts[3], 16)
        except ValueError:
            continue
        idx = 4
        lemmas: list[str] = []
        for _ in range(w_cnt):
            if idx >= len(parts):
                break
            w = parts[idx].replace("_", " ").lower()
            lemmas.append(w)
            idx += 2
        try:
            p_cnt = int(parts[idx])
        except (ValueError, IndexError):
            p_cnt = 0
        idx += 1
        hyper_offs: list[int] = []
        for _ in range(p_cnt):
            if idx + 3 >= len(parts):
                break
            pointer = parts[idx]
            try:
                target = int(parts[idx + 1])
            except ValueError:
                target = -1
            if pointer == "@" and target >= 0:
                hyper_offs.append(target)
            idx += 4
        clean = [w for w in lemmas if WORD_RE.fullmatch(w)]
        for w in clean:
            by_lex[lex_fn].add(w)
        hypers[offset] = hyper_offs
        off_lemmas[offset] = clean
    return by_lex, hypers, off_lemmas


def _closure_lemmas(
    roots: set[int],
    hypers: dict[int, list[int]],
    off_lemmas: dict[int, list[str]],
) -> set[str]:
    """Collect lemmas from synsets that have a root in their hypernym ancestors.

    We walk children: build reverse map first.
    """
    children: dict[int, list[int]] = defaultdict(list)
    for off, parents in hypers.items():
        for p in parents:
            children[p].append(off)
    seen: set[int] = set()
    stack = list(roots)
    out: set[str] = set()
    while stack:
        cur = stack.pop()
        if cur in seen:
            continue
        seen.add(cur)
        for w in off_lemmas.get(cur, []):
            out.add(w)
        for ch in children.get(cur, []):
            stack.append(ch)
    return out


def _find_offsets_by_lemma(
    path: Path, targets: set[str]
) -> set[int]:
    found: set[int] = set()
    for line in path.read_text(encoding="utf-8", errors="replace").splitlines():
        if not line or "|" not in line:
            continue
        left = line.split("|", 1)[0]
        parts = left.split()
        if len(parts) < 4:
            continue
        try:
            offset = int(parts[0])
            w_cnt = int(parts[3], 16)
        except ValueError:
            continue
        idx = 4
        for _ in range(w_cnt):
            if idx >= len(parts):
                break
            w = parts[idx].replace("_", " ").lower()
            if w in targets and WORD_RE.fullmatch(w):
                found.add(offset)
            idx += 2
    return found


def load_category_blocklist(dict_dir: Path) -> dict[str, set[str]]:
    """Return category -> lemmas to exclude."""
    data = dict_dir / "data.noun"
    if not data.is_file():
        raise SystemExit(f"WordNet data.noun missing: {data}")
    by_lex, hypers, off_lemmas = _parse_data_noun(data)

    body = set(by_lex.get(LEX_BODY, set()))
    # Diseases / pathogens / medical states
    disease_roots = _find_offsets_by_lemma(
        data,
        {
            "disease",
            "illness",
            "disorder",
            "symptom",
            "sickness",
            "pathology",
            "virus",
            "bacterium",
            "microorganism",
            "pathogen",
            "infection",
        },
    )
    diseases = _closure_lemmas(disease_roots, hypers, off_lemmas)
    # Ethnic / national / religious person + group lemmas
    eth_roots = _find_offsets_by_lemma(
        data,
        {
            "inhabitant",
            "native",
            "national",
            "religionist",
            "believer",
            "worshiper",
            "worshipper",
            "communicant",
            "muslim",
            "christian",
            "jew",
            "hindu",
            "buddhist",
            "sikh",
            "atheist",
            "islam",
            "christianity",
            "judaism",
            "hinduism",
            "buddhism",
        },
    )
    ethnic_religious = _closure_lemmas(eth_roots, hypers, off_lemmas)
    group_roots = _find_offsets_by_lemma(
        data, {"people", "populace", "religion", "faith", "sect", "nation", "citizenry"}
    )
    ethnic_religious |= _closure_lemmas(group_roots, hypers, off_lemmas)

    sexual = _closure_lemmas(
        _find_offsets_by_lemma(data, {"sex", "sexuality", "eroticism", "intercourse"}),
        hypers,
        off_lemmas,
    )
    drugs = _closure_lemmas(
        _find_offsets_by_lemma(
            data, {"drug", "narcotic", "opiate", "stimulant", "sedative", "alcohol"}
        ),
        hypers,
        off_lemmas,
    )
    death = _closure_lemmas(
        _find_offsets_by_lemma(data, {"death", "killing", "murder", "suicide", "slaughter"}),
        hypers,
        off_lemmas,
    )
    violence = _closure_lemmas(
        _find_offsets_by_lemma(
            data, {"violence", "assault", "battery", "torture", "terrorism", "crime"}
        ),
        hypers,
        off_lemmas,
    )

    # Religious/national adjectives often appear as -ic/-ian/-ish forms of noun lemmas
    derived: set[str] = set()
    for base in ethnic_religious:
        for suf in ("ic", "ian", "ish", "ese", "an"):
            derived.add(base + suf)
            if base.endswith("a"):
                derived.add(base[:-1] + suf)
            if base.endswith("m"):  # islam -> islamic
                derived.add(base + "ic")

    return {
        "noun_body": body,
        "noun_state_disease": diseases,
        "noun_person_ethnic_religious_national": ethnic_religious | derived,
        "sexual": sexual,
        "drugs": drugs,
        "death": death,
        "violence": violence,
    }
