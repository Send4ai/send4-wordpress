# Translations

The plugin is translated on [translate.wordpress.org](https://translate.wordpress.org/projects/wp-plugins/send4/),
not in this repository: WordPress.org builds a language pack from the approved strings and every
site set to that language downloads it with its updates. The plugin ships no `.mo` files of its own
(see `Send4_Plugin::on_init()`).

The files here are the source we import there, kept in git so a translation can be reviewed in a
pull request and updated when strings change.

| File | What it is |
| --- | --- |
| `send4-lt_LT.po` | Lithuanian for the plugin's own strings ("Stable (latest release)" on translate.wordpress.org). Made from `languages/send4.pot`. |
| `readme-lt_LT.po` | Lithuanian for the wordpress.org listing ("Stable Readme"). Made from `readme.pot`. |
| `readme.pot` | The strings translate.wordpress.org takes from `readme.txt`, written by `readme-pot.py`. |
| `readme-pot.py` | Splits `readme.txt` the way translate.wordpress.org does (it reproduces the 0.3.0 export string for string), so the listing can be translated before a release. |
| `check.py` | Checks that a translation keeps every placeholder, HTML tag, link and `<code>` span, and that the short description fits in 150 characters. |

## When strings change

```sh
make pot                                                       # languages/send4.pot from the code
python3 dev/translations/readme-pot.py readme.txt > dev/translations/readme.pot
msgmerge --update --no-fuzzy-matching --no-wrap dev/translations/send4-lt_LT.po languages/send4.pot
msgmerge --update --no-fuzzy-matching --no-wrap dev/translations/readme-lt_LT.po dev/translations/readme.pot
msgfmt --check --statistics -o /dev/null dev/translations/send4-lt_LT.po
python3 dev/translations/check.py dev/translations/*-lt_LT.po
```

`msgmerge` keeps every translation whose English is unchanged; new and changed strings come out
empty and changed ones also leave an obsolete `#~` copy of the old translation to work from.

## Lithuanian terms

Keep these when translating new strings, so the plugin screens and the listing use the same words.

| English | Lithuanian | Why |
| --- | --- | --- |
| AI | AI (not DI) | People in Lithuania search for "AI"; "DI" is correct but rarely typed. |
| contact form | kontaktinė forma | The form of the term people search for; Google suggests it as typed. |
| submission | užklausa | What a site owner calls an inquiry from a form. |
| lead | potencialus klientas | |
| SMS campaign | SMS kampanija; "SMS marketingas" once in the listing | "SMS marketingas" is searched more than "SMS rinkodara". |
| flow / trigger | srautas / paleidiklis | |
| site / plugin | tinklalapis / įskiepis | WordPress core's words. |

Formal „Jūs/Jūsų“ throughout. Names of screens and buttons inside the Send4 app stay in English,
because the app is English only.

## Getting a translation to users

1. Release the version the strings come from. translate.wordpress.org reads the strings from the
   released tag, so a string that is only on `main` cannot be translated there yet.
2. Signed in to WordPress.org, open the locale's page under
   [the project](https://translate.wordpress.org/projects/wp-plugins/send4/) (Stable, then Stable
   Readme) and use **Import Translations** with the `.po` file. Imported strings wait for approval.
3. Someone with editor rights for the locale approves them. For our own plugin that is a Project
   Translation Editor (PTE), asked for on the Polyglots blog, one locale at a time and only for a
   language the person speaks:
   [how to request it](https://make.wordpress.org/polyglots/handbook/plugin-theme-authors-guide/pte-request/).
   Unreviewed machine translation is not accepted.
4. Once 90% of the Stable strings are approved, WordPress.org builds the language pack. Approved
   readme strings show on the localized directory (for Lithuanian, lt.wordpress.org/plugins/send4/).
