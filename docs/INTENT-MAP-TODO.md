# Intent map: candidates for the owner (M44)

`pipeline/intent_map.json` is `{}` on purpose. The intent map ([SEARCH-BEHAVIOR.md](SEARCH-BEHAVIOR.md#intent-map)) maps
a word the shopper types to **category** and / or **tag** names that already exist in the catalog, and the names are
only known from the live export (`pipeline/db_export.py` output), which is not in this repository. Nothing was invented.

Candidate keys, from the real queries that returned nothing or the wrong thing (`بازی تفنگی` returned 0 results):

| key (normalized form) | looks for |
| --- | --- |
| `تفنگی` | shooter games |
| `شوتر` | shooter games |
| `ماشین سواری` | racing games |
| `فوتبال` | football games |
| `دخترانه` | girls' games / accessories |
| `انیمه` | anime-themed products |
| `ترسناک` | horror games |
| `دونفره` | two-player / co-op games |
| `کودک` | children's games |

**Since M51 fill it in the admin panel** ("نیت جستجو", `?p=intents`, [ADMIN.md](ADMIN.md#intent-page-m51)): add each key
there and pick its categories from the bundle's list, or let `pipeline/gen_intents.py` propose them from the
zero-result export and accept them in the page's "Import candidates" box. The panel checks that every category and tag
exists, so nothing has to be copied by hand. The file route below still works (the bundle's map is merged under the
panel's).

The file route (the format is `{"تفنگی": {"category": ["..."], "tags": ["..."]}}`, keys already normalized, at most a
handful of names per key):

1. In the admin panel's analytics, look at the categories and tags of the products that *should* answer each key (the
   tester page lists a result's id; the category and tag names are in the export's `category` and `tags` columns).
2. Copy the names **exactly** as the export has them; the build normalizes them and `build.py` fails on a key that is not
   in normalized form.
3. Edit `pipeline/intent_map.json`, build, upload, `/reload`.

An intent word is a **boost** on products the keyword and semantic tiers already returned (M34), and since M51 its
products are also **appended** when the answer has fewer than `search.intent_fill_min_results` (5) products (the intent
fill, [SEARCH-BEHAVIOR.md](SEARCH-BEHAVIOR.md#intent-fill)). `بازی تفنگی` therefore lists the shooter games even when the
semantic tier returns nothing for it.
