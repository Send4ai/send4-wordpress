<a href="https://wordpress.org/plugins/send4/"><img src=".wordpress-org/banner-1544x500.png" alt="Send4 for WordPress forms. Every lead gets an answer. You get the booking. Beside the headline, the text conversation an AI assistant has with a new lead, ending in a booked call." width="100%"></a>

# Send4 for WordPress

[![WordPress.org version](https://img.shields.io/wordpress/plugin/v/send4?label=wordpress.org)](https://wordpress.org/plugins/send4/)
[![Tested up to](https://img.shields.io/wordpress/plugin/tested/send4)](https://wordpress.org/plugins/send4/)
[![Requires PHP](https://img.shields.io/wordpress/plugin/required-php/send4)](https://wordpress.org/plugins/send4/)
[![CI](https://github.com/Send4ai/send4-wordpress/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/Send4ai/send4-wordpress/actions/workflows/ci.yml)
[![License: GPL v2 or later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)](LICENSE)

Send4 is SMS and email lead follow-up for WordPress forms. When someone submits a Contact Form 7, WPForms,
Gravity Forms, Elementor Pro, Fluent Forms, Forminator, Ninja Forms or Formidable Forms form,
this plugin hands the submission to your
[Send4](https://send4.ai) account, and an AI assistant texts that person in about a minute: it
answers their questions, asks your qualifying questions, and books a call. In Send4 that is a
two-way SMS conversation with lead qualification, appointment booking on the Send4 calendar and
round-robin lead routing; the plugin's job is to get each submission from a form you turned on
there. A form that only asks for an email address works too: your flow emails that person instead,
from a mailbox you connect in Send4.

- **No code.** Connect with one button, pick the field that holds the phone number or the email
  address, turn the form on.
- **Outages covered.** If Send4 cannot be reached, the submission waits in a queue on your site and is
  retried for about a day and a half.
- **Context included.** The other fields a visitor fills in are passed along, so the AI assistant
  knows what the person asked for. Password and card-payment fields are left out.
- **Nothing hidden.** The dashboard shows, per form, whether the last submission arrived and whether
  a Send4 flow is listening for it.
- **Numbers that can be texted.** Optionally adds a country picker to the phone field. A separate
  setting refuses a number with no country code while the visitor is still on the form.

<p>
  <img src=".wordpress-org/screenshot-1.gif" alt="The text conversation an AI assistant has with a new form lead, a message at a time. Beside it, four steps light up as it goes: speed to lead, lead qualification, appointment booking, round-robin routing." width="49%">
  <img src=".wordpress-org/screenshot-4.gif" alt="A contact form on a site's front end. A visitor opens the country picker on the phone field, chooses United Kingdom, and sends the form; then Send4 writes back: a text conversation and an email." width="49%">
</p>

Send4 is a paid service, and this plugin is the WordPress half of it: you need a Send4 account and a
number to text from. [What it does for your site](https://send4.ai/integrations/wordpress).

## Install

In wp-admin, go to **Plugins → Add Plugin** (**Add New Plugin** or **Add New** before WordPress 6.8),
search for **Send4**, then install and activate it.
Or, with WP-CLI:

```bash
wp plugin install send4 --activate
```

The plugin's page in the directory is <https://wordpress.org/plugins/send4/>. Each
[GitHub release](https://github.com/Send4ai/send4-wordpress/releases/latest) carries the same
`send4.zip`, for a manual upload.

It needs WordPress 6.2 or later, PHP 7.4 or later, and at least one of the form plugins below.

## Set up

1. Go to **Send4 → Connection** and press **Connect with Send4**. Approve the connection in Send4;
   you are brought back to WordPress and see "Connected to *your account*".
2. Go to **Send4 → Forms & Triggers**, choose a form, pick the field that holds the phone number or
   the email address, and enable it.
3. In Send4, create a flow whose trigger is **WordPress form**, tick the forms it should listen for
   (they are listed by name, because the plugin reports them), and turn the flow on. Until it is on,
   nobody hears back.

Prefer to paste a key? Create an API key in Send4 with the **WordPress plugin** permission and paste
the client ID and secret on the Connection screen instead. Use one key per website: Send4 binds a
key to the site it was created for and refuses submissions that arrive from anywhere else.

## Supported form plugins

| Form plugin | Notes |
|---|---|
| Contact Form 7 | |
| WPForms, including Lite | A field that already has WPForms Pro's Smart phone picker keeps it; Send4 does not add a second one. |
| Gravity Forms | Set the phone field's format to **International** to get the picker and the country-code check. |
| Elementor Pro | A popup that Elementor loads over AJAX after the page has loaded needs the [`send4_phone_targets`](#hooks) filter to get the picker. |
| Fluent Forms 5.0 or later | The free plugin has no phone field: collect the number in a Simple Text field. A Numeric field cannot hold a `+`, so it gets neither the picker nor the country-code check. A Mask Input gets no picker, and no check unless its mask begins with `+`. A Pro Phone field with **Validate Phone Number** on keeps Fluent Forms' own picker. Conversational forms get no picker; the check on submission still runs. |
| Forminator | Custom forms only, not polls or quizzes. A phone field set to **National** validation, or a **Character Limit** under 16, gets neither the picker nor the country-code check; **International** keeps Forminator's own picker and the check. A form with **Load form using AJAX** on needs the [`send4_phone_targets`](#hooks) filter to get the picker. Choices arrive as their labels, uploads as links. A form paid through Stripe Checkout is sent once the payment is confirmed. A submission Forminator stores and then reports as failed, such as a Post Data form whose post could not be created, is not sent. Forminator 1.45 and later. |
| Ninja Forms | A phone field with an **Input Mask** gets no picker, and no country-code check either unless it is a custom mask that begins with `+`. Set the mask to "none" to use both. A phone field that conditional logic has hidden is not checked. Builder previews are not sent. Ninja Forms 3.4 and later. |
| Formidable Forms | A phone field with a custom **Format**, or Pro's International format, gets neither the picker nor the country-code check. A **Save and Continue** draft is sent when the visitor finishes it, not when they save it. Uploads arrive as links. Spam, imported entries, repeater rows and Dynamic fields are not sent. |

Using another form plugin? [Open an issue](https://github.com/Send4ai/send4-wordpress/issues/new/choose).
Each one is a single adapter class; see [Adding a form plugin](#adding-a-form-plugin).

## What leaves your site

Nothing is sent until you start connecting the site to Send4, and no visitor's submission is sent
until you also enable a form. After that:

- **Submissions** on the forms you enabled: the phone number, name and email you mapped, the other
  fields the visitor filled in (never a password or card-payment field, nor an empty one), the
  form's name and key, your site URL, and a submission identifier made of the form's key, the form
  plugin's entry number or the time, and a short code.
- **A description of your forms**, up to 200 of them: each form's name, key and form plugin, whether
  it is enabled, and each field's key, label and type, with the choices of a field that offers a
  list. Never a submitted value. This is what lets you pick your forms from a
  list in Send4's flow builder.
- **Which versions the site runs**: this plugin, WordPress, PHP and WooCommerce if present, the
  site's language, and whether it is a multisite network.

By default everything goes to `https://app.send4.ai`, over HTTPS. The full list, with when each request is
made, is under **External services** in [`readme.txt`](readme.txt), which is also what the
WordPress.org listing shows. Send4's [terms](https://send4.ai/terms) and
[privacy policy](https://send4.ai/privacy) apply.

The submissions you forward contain personal data about your visitors. Your form needs a clear
consent line saying that submitting it means Send4 may text or email them, and your privacy policy should
name Send4 as a processor.

## How it works

The plugin is a thin client: it holds no business logic beyond mapping fields and not losing
submissions.

```
form plugin hooks ──► Normalizer ──► Delivery (sync POST, 3s) ──► Send4
                          ▲                     │
             per-form field mapping             └─► retry queue (WP-Cron, ~1.5 days)

     adapters ──► Form descriptors ──► Forms sync (PUT, on change + daily) ──► Send4
```

- **The visitor is not kept waiting on Send4.** Each request the plugin makes while the visitor
  waits gives up after three seconds; a submission that did not get through is stored in a table in
  your database, and the visitor sees their normal confirmation.
- **Retries back off**: after a minute, five minutes, fifteen, an hour, then every six hours, for
  about a day and a half in total.
- **A retry does not make a second lead.** Retries reuse the same submission identifier, and an
  identical submission within 60 seconds counts as a repeat.
- **Deactivating keeps the queue and the connection; uninstalling removes them**, along with every
  option the plugin created. The queue can hold lead data, so it does not outlive the plugin.

## WP-CLI

| Command | What it does |
|---|---|
| `wp send4 status` | Prints a one-screen summary of the plugin's state. |
| `wp send4 connect --client-id=<id> --client-secret=<secret>` | Verifies API credentials against Send4, then stores them. Pass `-` as the secret to read it from STDIN. |
| `wp send4 handshake` | Runs the connection test and prints the flows listening for WordPress forms. |
| `wp send4 forms` | Lists the forms Send4 can see on this site. |
| `wp send4 enable <form_key> [--phone=<field>] [--email=<field>] [--name=<field>]` | Maps a form's fields and starts sending it to Send4. At least one of `--phone` and `--email` is required. |
| `wp send4 disable <form_key>` | Stops sending a form to Send4. |
| `wp send4 sync_forms [--force]` | Reports this site's detected forms to Send4. |
| `wp send4 queue` | Shows what is waiting in the retry queue. |
| `wp send4 run_queue` | Attempts every queued submission that is due. |
| `wp send4 requeue` | Puts failed submissions back on the queue. |

A form key is the form plugin's slug and the form's id, as in `contact-form-7:42`.

Without a shell, **Tools → Site Health** has the same facts: two tests (the connection, and the
retry queue) and a Send4 section on the Info tab to paste into a support request. Neither
contacts Send4, and the account name and client ID are left out of the copied text.

## Hooks

All of these are filters.

| Filter | What it changes | Arguments |
|---|---|---|
| `send4_envelope` | The payload for one submission, just before it is queued or sent. | `$envelope`, `$submission`, `$mapping` |
| `send4_form_adapters` | The list of form plugin adapters. | `$adapters` |
| `send4_duplicate_window` | How many seconds an identical submission counts as a repeat. Default 60; return 0 to send every one. | `$seconds`, `$envelope` |
| `send4_phone_error_message` | What a visitor is told when their phone number is refused. | `$message`, `$reason`, `$form_key` |
| `send4_phone_default_country` | The country a form's phone picker starts on, as a lowercase ISO 3166-1 alpha-2 code. | `$country`, `$form_key` |
| `send4_phone_targets` | The forms that get a phone picker on this page, for a form the plugin cannot see render. | `$targets` |
| `send4_phone_calling_codes` | The table of country calling codes the phone check accepts. | `$codes` |
| `send4_detection_limit` | How many forms one adapter lists. Default 500. | `$limit` |
| `send4_queue_time_budget` | How many seconds one queue run may spend sending. Default 20. | `$budget` |
| `send4_privacy_batch` | How many queue rows one privacy export or erase call reads. Default 500. | `$batch` |

Fields you did not map travel in `$envelope['data']`, keyed by a slug of their label. To keep one
of them on your site:

```php
add_filter( 'send4_envelope', function ( $envelope ) {
	unset( $envelope['data']['internal_notes'] );
	return $envelope;
} );
```

### Adding a form plugin

An adapter is one class that implements `Send4_Form_Adapter`: a slug, a name, whether the form
plugin is active, the forms it has, and its submission hook. Register it before Send4 reads the
list, which it does on `plugins_loaded` at priority 20:

```php
add_action( 'plugins_loaded', function () {
	if ( ! interface_exists( 'Send4_Form_Adapter' ) ) {
		return; // Send4 is not active.
	}

	require_once __DIR__ . '/class-my-forms-adapter.php';

	add_filter( 'send4_form_adapters', function ( $adapters ) {
		$adapters[] = new My_Forms_Adapter();
		return $adapters;
	} );
} );
```

Three optional interfaces add to it: `Send4_Validating_Adapter` (refuse a phone number at the form
plugin's validation stage), `Send4_Findable_Adapter` (look one form up by id on a site with more
forms than the detection limit) and `Send4_Truncating_Adapter` (say when a listing stopped early).
The adapters in [`includes/adapters/`](includes/adapters) are the reference.

## More questions

The plugin's page on WordPress.org answers the questions most people ask first. These are the
rest: the details of what is sent, the phone check and the country picker.

<details>
<summary>How do I text a lead as soon as they submit a contact form?</summary>

Connect the plugin to Send4, then go to **Send4 → Forms & Triggers**, pick the form, choose the
field that holds the phone number and turn the form on. In Send4, a flow with a **WordPress form**
trigger texts each new lead in about a minute. The steps are the same for every supported form
plugin.

</details>

<details>
<summary>What is speed to lead?</summary>

Speed to lead, or lead response time, is how long a new lead waits for the first reply after sending
a form. The longer it is, the more leads go cold. With this plugin and a flow in Send4, the first
reply is a text in about a minute.

</details>

<details>
<summary>Do I need a phone number field?</summary>

A phone number field or an email field. Send4 texts a number and emails an address, so the plugin
refuses to enable a form until you tell it which field holds one of them, and a submission with
neither is not sent: it has nobody to reach. With only an email field mapped, Send4 cannot text
those leads: the form's flow has to be set to reach the lead by email in its WordPress trigger, and
it sends from a mailbox you connect in Send4 (any SMTP and IMAP mailbox, or Microsoft 365), on a
plan that lets that mailbox write first. The plugin warns on the form's screen and in the forms list
when the flow a form starts texts and the form has no phone field, or emails and the form has no
email field.

</details>

<details>
<summary>A form sends, but nobody is texted. Why?</summary>

Open **Send4 → Dashboard**. When your Send4 account cannot reach anyone yet, a card at the top,
"Before Send4 can reach your leads", lists each missing step: an active plan, a flow listening for
your forms, the phone number Send4 texts from and the account that number sends through, or, for a
flow that emails, the mailbox it sends from. Each step
links to the page in Send4 that fixes it. A submission the dashboard shows as delivered is not lost: Send4 has it.

</details>

<details>
<summary>Which number are my leads texted from?</summary>

One you connect in Send4. Send4 sends through your own Twilio or Vonage account: add the account's
keys under **Settings → Integrations → Provider credentials** in Send4, add the phone number under
**Settings → Phones**, and put the reply addresses Send4 shows you into your Twilio or Vonage
console so that answers come back. The account, the number and what they cost are yours, and so are
the rules your country sets for business texting, such as 10DLC registration in the United States.

</details>

<details>
<summary>What happens to fields I do not map?</summary>

They are sent as context, keyed by their label, and Send4 gives them to the AI assistant so it can
answer questions about what the person actually asked for. A field left empty is skipped, and
password and card-payment fields are never sent.

</details>

<details>
<summary>Does the visitor wait for Send4?</summary>

Not for long. Each request the plugin makes to Send4 has a three-second limit, and a submission
normally takes one request. If Send4 has not answered in time, the submission goes into a retry
queue on your site, and the visitor sees their normal confirmation as usual.

</details>

<details>
<summary>What if Send4 is down?</summary>

The submission is stored in a table in your database and retried on a backoff — after a minute, five
minutes, fifteen, an hour, then every six hours for about a day and a half. Retries reuse the same
submission identifier, which is how Send4 recognises a submission it already has.

</details>

<details>
<summary>Why would a form refuse a phone number?</summary>

Only if you turned on **Refuse a submission whose phone number has no country code** for that form
(it is off by default). Send4 texts the lead, and a text needs the full international number: `+44
20 7946 0958`, not `020 7946 0958`. The plugin never guesses a country code for a number that has
none — it asks the visitor to add one instead, with the message "Please enter your phone number with
its country code, starting with + — otherwise we cannot text you back."

The check is deliberately loose: a leading `+` (or `00`) and a real country code, 7 to 15 digits. It
does not second-guess the length of a number inside a country. An empty, optional phone field is
never refused.

Every number a form refuses when it is submitted is written to the activity log on the Send4
dashboard with the form, the reason and the shape of what was typed — the first two or three digits
and how many there were, as in `86••••••• (9 digits)` — but never the number itself. That is enough
to see that visitors are typing the national format, and not enough to call one of them. The
dashboard also counts refusals per form. With the country picker on, most mistyped numbers are
stopped in the visitor's browser before the form is sent, and those are not logged. To see which
forms check, run `wp send4 forms` and read the `validates` column.

Developers can change the message with the `send4_phone_error_message` filter, and add a country
calling code with `send4_phone_calling_codes`.

</details>

<details>
<summary>What does the country picker do?</summary>

With **Add a country picker to the phone field** on, the visitor chooses a country from a searchable
list, the number is formatted as they type, and it is sent to your form plugin as `+37060012345`. It
is added to the field you mapped as the phone number, whether that is a phone field or a plain text
field — you do not need to rebuild your form.

It loads only on pages that show a form with the picker on. If you use a page cache, clear it after
changing the setting.

On Gravity Forms, set the phone field's format to **International**. The "Standard" format only
accepts North American numbers written `(###) ###-####` and would refuse the number the picker
sends, so a field in that format gets no picker and no country-code check. The form's Send4 settings
say so when that is the case.

</details>

<details>
<summary>What about visitors with JavaScript turned off?</summary>

They see your form exactly as before, with no picker. If the form refuses numbers without a country
code, the check still runs when they submit, so they will be asked to type the `+` and country code
themselves. Nothing is lost: they can fix it and send the form again.

</details>

<details>
<summary>The picker does not appear in my Elementor popup</summary>

A popup Elementor loads *after* the page has loaded, over AJAX, is the one case the plugin cannot
see — Elementor decides what that response contains. The check on submission still works; only the
picker is missing. Declare the form yourself, with the popup's form widget id (the `data-id` on the
widget) and the phone field's ID:

```php
add_filter( 'send4_phone_targets', function ( $targets ) {
	$targets[] = array(
		'scope'    => '[data-id="a1b2c3d"]',
		'input'    => '[name="form_fields[phone]"]',
		'validate' => true,
	);
	return $targets;
} );
```

</details>

<details>
<summary>I use WPForms Pro's Smart phone field. Will I get two pickers?</summary>

No. If a field already has a picker, Send4 leaves it alone, and the check on submission still
applies if you turned it on for that form.

</details>

<details>
<summary>Does it phone home if I do not configure it?</summary>

No. Until you start connecting the site, the plugin makes no outbound requests at all.

</details>

<details>
<summary>Is this two-way SMS?</summary>

Yes. The lead can answer the text and the AI assistant replies, for as long as the conversation
takes. A person on your team can take over at any point, and anyone who texts STOP is opted out.

</details>

<details>
<summary>Does it qualify leads and book appointments?</summary>

Yes, in Send4. The flow you build there decides what the AI assistant does with each lead: lead
qualification with your own questions, appointment booking on your Send4 calendar, and round-robin
lead routing to the next salesperson. The plugin's part is getting each submission from a form you
turned on there.

</details>

## Contributing

Bug reports and pull requests are welcome. [CONTRIBUTING.md](CONTRIBUTING.md) covers the local
environment, the tests and how a release is cut. In short:

```bash
make install   # WordPress, the free form plugins and seeded test forms, in Docker
make test      # PHPUnit against a real WordPress
make lint      # PHPCS (WordPress Coding Standards), PHPStan and ESLint
```

For a question about using the plugin, ask in the
[support forum](https://wordpress.org/support/plugin/send4/).

## Security

Please report a vulnerability privately, not in a public issue. [SECURITY.md](SECURITY.md) says how.

## License

GPL v2 or later. See [LICENSE](LICENSE). The bundled
[intl-tel-input](https://github.com/jackocnr/intl-tel-input) is MIT licensed; its licence is in
[`public/lib/intl-tel-input/`](public/lib/intl-tel-input).
