# Passphrase word-list pipeline

Builds diceware-style word lists for `oe-module-openpgp`. Passphrase language
is independent of the OpenEMR UI language.

## Layout

```
wordlists/
  <lang>.txt              # shipped list (only when status is reviewed)
  <lang>.candidate.txt    # pending review
  <lang>.status           # candidate | reviewed (reviewer, date)
  SOURCES.txt             # per-language source + licence
  pipeline/
    build.py              # generic builder
    languages/<lang>.json # per-language config
    filters/              # shared blocklists / homophones / silent patterns
    cache/                # downloaded corpora (gitignored locally OK)
```

## Status gate

Settings offer a language only when:

1. `<lang>.status` contains `status: reviewed`
2. The word list file exists and has >= 5793 words (four-word entropy)

## Stage corpora

`build.py` reads local files listed in `pipeline/languages/<lang>.json`. On a
fresh checkout those paths do not exist yet. Create `/tmp/openpgp-wordlists`
and place the inputs there before running the build commands.

English (`en-US`):

1. Download Princeton WordNet 3.1 and extract it so both
   `/tmp/openpgp-wordlists/dict` and `/tmp/openpgp-wordlists/dict/data.noun`
   exist.
2. Download FrequencyWords English `en_full.txt` from
   https://github.com/hermitdave/FrequencyWords and save it as
   `/tmp/openpgp-wordlists/en_full.txt`.

Russian (`ru`):

1. Download the Zalilex release from https://doi.org/10.5281/zenodo.15235590
   and extract it so these files exist:
   `/tmp/openpgp-wordlists/zalilex-v1.0.0/zal_forms.csv`
   `/tmp/openpgp-wordlists/zalilex-v1.0.0/zal_lexemes.csv`
2. Download FrequencyWords Russian `ru_full.txt` and save it as
   `/tmp/openpgp-wordlists/ru_full.txt`.

Norwegian (`nb`) uses `/tmp/openpgp-wordlists/lemma.txt`,
`fullformsliste.txt`, `no_full.txt`, and `no_50k.txt` as listed in
`pipeline/languages/nb.json`. A missing frequency file makes the builder exit
with `frequency file missing`.

## Build one language

```bash
python3 wordlists/pipeline/build.py --lang en-US
python3 wordlists/pipeline/build.py --lang nb
python3 wordlists/pipeline/build.py --lang ru
```

`build.py` accepts `--lang`, `--report`, and `--samples`. Outputs go to
`wordlists/` as `<lang>.candidate.txt` only. The writer does not overwrite a
reviewed `.txt`. Rebuilding `ru` overwrites `ru.candidate.txt` and
`ru.ranks.txt`. Copy those files and `ru.review-notes.txt` before a rebuild if
native-speaker review is still in progress. Every word is Unicode NFC.

## Entropy

Fixed four-word passphrases. Lists below 5793 words are marked **not offered**;
do not loosen filters or switch to five words.
