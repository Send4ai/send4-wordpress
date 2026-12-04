=== AI SMS & Email Lead Follow-up for Contact Forms by Send4 ===
Contributors: send4
Tags: sms, lead follow-up, lead generation, contact form 7, wpforms
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI SMS and email lead follow-up for Contact Form 7, WPForms, Gravity Forms, Elementor, Fluent Forms and more: a real conversation in about a minute.

== Description ==

Send4 is SMS and email lead follow-up for WordPress forms. When someone submits a Contact Form 7, WPForms, Gravity Forms, Elementor Pro, Fluent Forms, Forminator, Ninja Forms or Formidable Forms form, this plugin hands the submission to your Send4 account, and an AI assistant texts that person in about a minute. Following the flow you build in Send4, it answers their questions, asks your qualifying questions, and books a call. A form that only asks for an email address works too: your flow emails that person instead, from a mailbox you connect in Send4.

https://www.youtube.com/watch?v=BjpL2q-ohSk

It is a conversation, not one automatic reply. The AI assistant keeps talking with the lead: it answers what they write back, message after message. It writes each reply from what the lead just said, and where you want your exact words you write them into the flow. It reads each reply to decide what comes next in the flow you built: answer the question, ask the next one, offer a time for a call, or hand over to a person. Anyone on your team can take over at any point, and a lead who texts STOP is opted out.

A lead that comes through a contact form goes cold while it waits for an answer. The name for that gap is speed to lead, or lead response time: how long a new lead waits for the first reply. Send4 brings it down to about a minute, without anyone on your team watching the inbox.

👉 [What it does for your site](https://send4.ai/integrations/wordpress) | [Send4](https://send4.ai) | [Source code on GitHub](https://github.com/Send4ai/send4-wordpress)

= 💬 What Send4 does with a lead =

* **SMS lead follow-up.** A flow in Send4 texts each new form lead and keeps the conversation going, answering what the lead writes back. It is two-way SMS, not a one-way notification.
* **Written for that lead.** The AI assistant writes its replies itself, from what the lead just said and what your form already told it. Where you want your exact words, you write them into the flow.
* **It decides what comes next.** It reads each reply and follows the path of your flow that fits: answer a question, ask the next one, offer a time, or hand over to a person.
* **Email follow-up.** A flow can email the lead instead of texting, from your own mailbox connected in Send4, and the lead replies to that like any other email.
* **Lead qualification.** The AI assistant asks the questions you would ask yourself, before a salesperson spends time on the lead.
* **Appointment booking.** It offers a time for a call, and the booking goes on your Send4 calendar.
* **Round-robin lead routing.** Each qualified lead goes to the next salesperson in turn.
* **A person can take over.** Anyone on your team can step into a conversation whenever they want to.

= 🧩 A no-code flow builder =

In Send4 you decide what happens to a lead in a visual flow builder, with no code. A flow starts from a trigger, here your WordPress form, and each step is a card you connect to the next: Send message, Collect fields, Schedule appointment, Transfer to human, Assign member, Alert. Start from a ready-made flow or an empty one, run it in the Test drawer as a pretend lead before anyone is texted, and switch it on.

= 📣 Inbound and outbound =

Inbound: each lead from a form you turned on gets an answer, and your flow decides the rest: your qualifying questions, an offer of a call, a handover to your team. Outbound: text or email a list you bring with a campaign, and the AI assistant handles the replies the same way, down to the booking. The list can be people who have not heard from you before, where the law lets you write to them: who is on it is your decision and your responsibility. Send4's terms ask for a lawful basis for every contact and forbid unsolicited bulk messages. Anyone who texts STOP is opted out.

= ✉️ Two-way SMS and two-way email =

SMS and email are on every plan. Texts go through your own Twilio or Vonage number, and the lead can answer every one. The AI assistant answers email too, the lead replies to it like any other email, and a person on your team can take over. To email a new form lead first, Send4 writes from your own mailbox, which you connect in Send4 (any SMTP and IMAP mailbox, or Microsoft 365). Writing first from your mailbox is not on every plan: if yours leaves it out, the plugin's dashboard says so.

= 📊 Analytics and drop-off =

Send4 counts what happens after the form: conversations started, replies, details collected and bookings, over time and for each flow. The drop-off report shows the card at which conversations stop, so you know which question to change.

= 🔌 What the plugin does =

* **No code, no webhooks.** Connect with one button, pick the field that holds the phone number or the email address, and turn the form on.
* **Works with the forms you have.** Contact Form 7, WPForms (including Lite), Gravity Forms, Elementor Pro, Fluent Forms, Forminator, Ninja Forms and Formidable Forms.
* **Context included.** The other fields a visitor fills in are passed along, so the AI assistant knows what the person asked for. Password and card-payment fields are left out.
* **Outages covered.** If Send4 cannot be reached, the submission waits in a queue on your site and is retried for about a day and a half.
* **Numbers that can be texted.** Optionally adds a country picker to your phone field, and asks the visitor for a country code while they are still on the form.
* **Nothing hidden.** A dashboard in wp-admin shows how each form's submissions ended up, what is waiting to be retried, and how many Send4 flows are listening.
* **Site Health and WP-CLI.** Tools → Site Health reports on the connection and the retry queue, and `wp send4 status` prints both from a shell.

= ⚙️ How it works =

1. A visitor submits one of your forms.
2. The plugin sends the submission to Send4. Your visitor sees their usual confirmation; if Send4 is slow to answer, the plugin stops waiting and sends it again later from its queue.
3. In Send4, a flow, the workflow you build for that form, takes over: the AI assistant texts or emails the lead, answers whatever they write back, asks your qualifying questions, books a call on your Send4 calendar and hands the lead to your team.

= 🤖 Send4 works with Claude and ChatGPT =

Send4 has an MCP server. People in your Send4 workspace can connect their own AI assistant, such as Claude, ChatGPT, Grok, Mistral Vibe or Perplexity, and ask it in their own words to build the flow for one of your forms, or how your form leads are doing: which flow lost the most people this week, or why a conversation stopped. An admin switches it on in Send4 and decides what it may change, and it is separate from the AI assistant that texts your leads.

= ✅ What you need =

**A Send4 account, and a number to text from or a mailbox to email from.** Send4 is a paid service; this plugin is the WordPress half of it. Send4 texts your leads through your own Twilio or Vonage account, which you connect in Send4. A form that collects only an email address needs no number. Send4 emails those leads from your own mailbox instead: connect it in Send4 (any SMTP and IMAP mailbox, or Microsoft 365) and set the flow's WordPress trigger to reach the lead by email. Not every plan lets your mailbox write first. Until everything is in place, the plugin's dashboard lists what is still missing, with a link to fix each step in Send4.

= 🐞 Bugs and security =

* Found a bug? [Open an issue on GitHub](https://github.com/Send4ai/send4-wordpress/issues).
* Found a security problem? Please report it privately, as the [security policy](https://github.com/Send4ai/send4-wordpress/security/policy) describes.

= 📝 Trademarks =

Contact Form 7, WPForms, Gravity Forms, Elementor, Fluent Forms, Forminator, Ninja Forms, Formidable Forms, Twilio, Vonage, Claude, ChatGPT, Grok, Mistral Vibe and Perplexity are trademarks or product names of their respective owners. Send4 is not affiliated with or endorsed by them.

== External services ==

This plugin sends data to [Send4](https://send4.ai), the service it integrates with. Nothing is transmitted until you start connecting the site to Send4, and no visitor's submission is sent until you also enable a form.

* **Connecting.** Pressing **Connect with Send4** sends your site's address and the address of this plugin's Connection screen in wp-admin, so that Send4 can create an API key bound to this site and send you back here to finish; the one-time code it returns is then exchanged for that key. If you paste an API key instead, the key is sent to Send4 to obtain an access token and to confirm which account it belongs to.
* **What is sent:** for each submission on an enabled form — the phone number, name and email address you mapped; the other fields the visitor filled in, except password and card-payment fields and fields left empty; the form's name and key; your site URL; and a submission identifier used to avoid sending the same lead twice. The identifier is the form's key, then the form plugin's entry number or, where there is none, the time of the submission, then a short code. A retry reuses it.
* **When:** at the moment the form is submitted, and again on a retry when that attempt did not get through.
* **Where:** to `https://app.send4.ai` by default, over HTTPS.
* **A list of your forms.** So that Send4 can offer your forms by name when you build a flow, the plugin also sends a description of the forms it detects, up to 200 of them: each form's name and key, the form plugin it belongs to, whether you have enabled it here, and each field's key, label and type, with the choices of a field that offers a list. **No submitted values are included** — this describes the shape of your forms, not anything a visitor typed. It is sent when you connect the site (before any form is enabled), when you change a form's settings, once a day, and when you press **Sync forms to Send4**.
* **Which versions this site runs.** With the list of forms, the plugin sends the version of this plugin, of WordPress, of PHP and, when it is installed, of WooCommerce, the site's language, and whether the site is part of a multisite network. Send4 uses this to know which versions are still in use before it changes anything they depend on.
* **Checking the account.** When you open the plugin's screens, and once a day, the plugin asks Send4 which flows listen for this site's forms, whether your account is ready to reach your leads, and which version of this plugin Send4 needs. These requests carry an access token and the User-Agent described below. When the token has expired, the plugin sends the connection's client ID and secret to get a new one.
* **With every request** the plugin identifies itself and its version, and includes your site's address, in the HTTP User-Agent header.
* Send4's [terms of service](https://send4.ai/terms) and [privacy policy](https://send4.ai/privacy)

Because the data you forward includes personal information about your visitors, tell them so. Your form needs a clear consent line explaining that submitting it means Send4 may text or email them, and your privacy policy should name Send4 as a processor. In the United States, SMS follow-up is also regulated by the TCPA and carrier 10DLC rules; get consent language right before you switch a form on.

== Installation ==

1. Install and activate the plugin.
2. In WordPress, go to **Send4 → Connection** and press **Connect with Send4**. Approve the connection in Send4; you are brought back to WordPress and should see "Connected to *your account*".
3. Prefer to paste a key? In your Send4 dashboard, create an API key with the **WordPress plugin** permission, copy the client ID and secret (the secret is shown only once), and paste both on the same screen instead.
4. Go to **Send4 → Forms & Triggers**, choose a form, pick the field that holds the phone number or the email address, and enable it.
5. In Send4, create a flow whose trigger is **WordPress form**, and tick the forms it should listen for — they are listed by name, because the plugin reports them. Choose "All forms" to accept every form on this site.
6. Turn the flow on. Until it is on, nobody hears back.

Use one API key per website. Send4 binds a key to the site it was created for and refuses submissions that arrive from anywhere else.

== Frequently Asked Questions ==

= Installation instructions =

Prefer to watch? The [setup guide on YouTube](https://www.youtube.com/watch?v=JBF2x6pV9MI) (2:40) shows each of these steps, then a first test conversation by text and by email.

1. In WordPress, open **Plugins → Add Plugin** (before WordPress 6.8 it is called **Add New Plugin** or **Add New**), search for Send4, then select **Install Now** and **Activate**.
2. Open **Send4 → Connection** and select **Connect with Send4**. Sign in to Send4, check the site address and approve it; you are brought back to WordPress, connected.
3. Open **Send4 → Forms & Triggers**, choose a form, pick the field that holds the phone number or the email address, tick **Send submissions from this form to Send4** and save.
4. In Send4, create a flow whose trigger is **WordPress form**, tick the forms it should listen for, and turn it on.

= Which form plugins does it work with? =

Contact Form 7, WPForms (including Lite), Gravity Forms, Elementor Pro, Fluent Forms, Forminator, Ninja Forms and Formidable Forms are supported today. Each one is a small adapter class. Is yours missing? [Ask for it on GitHub](https://github.com/Send4ai/send4-wordpress/issues).

= Does the AI assistant reply once, or keep the conversation going? =

It keeps going. The AI assistant answers what the lead writes back, message after message, and writes each reply from what the lead just said. As it goes it decides what comes next from the flow you built: ask another of your questions (lead qualification), offer a time and book it on your Send4 calendar (appointment booking), give the lead to the next salesperson (round-robin lead routing), or hand the conversation to a person. Your flow sets what gets asked and when to book, and where you want your exact words you write them in; the AI assistant writes the rest. A person on your team can take over at any point, and a lead who texts STOP is opted out.

= Is Send4 an AI SDR? =

It does both halves of that job. Inbound, with the flow you build, it answers each new lead by text or email, asks your qualifying questions, books the call and gives the lead to the next salesperson. Outbound, a campaign texts or emails a list you bring, and the AI assistant handles the replies, down to the booking. The list can be people who have not heard from you before, where the law lets you write to them: who is on it is your decision and your responsibility. What Send4 does not do is find the contacts for you.

= Does Send4 work with Twilio or Vonage? =

Yes, and to text your leads it needs one of them: Send4 sends and receives texts through your own Twilio or Vonage account. You add the account's keys and your number in Send4 once, and every flow can use them. Twilio or Vonage bills each text to your own account, and Send4 does not add a fee per message. [How to connect Twilio or Vonage](https://send4.ai/support/own-twilio-or-vonage/).

= Is technical knowledge required? =

No code, and nothing to set up on your server. In WordPress it is three steps: connect with one button, pick the field that holds the phone number or the email address, turn the form on. In Send4 you build the flow from a ready-made one or card by card. The one part that takes some care is connecting Twilio or Vonage: you copy keys from their dashboard into Send4, and paste the addresses Send4 shows you back into theirs. The help centre walks through it.

= Can I use Send4 with ChatGPT or Claude? =

Yes. Send4 has an MCP server, so people in your workspace can connect their own AI assistant, such as Claude, ChatGPT, Grok, Mistral Vibe or Perplexity, or a code editor, and ask about your flows, campaigns and usage in their own words: "Which flow lost the most people this week?" or "Why did yesterday's conversation from the quote form stop?". An admin switches it on in Send4 under **Settings → Integrations → AI assistants** and decides what a connected assistant may read and change. By default it can only read. Allowed to build flows, it can be asked for one: "Build a flow for my Request a quote form: text the lead, ask my two questions and book a call" gives you a draft, and switching it on still waits for your yes. This is part of Send4, not of this plugin, and it is separate from the AI assistant that texts your leads. [How to allow AI assistants](https://send4.ai/support/allow-ai-assistants/).

= How can I reach the support team? =

Email [support@send4.ai](mailto:support@send4.ai), or look in the [help centre](https://send4.ai/support/). For a problem with the plugin itself you can also post in the [support forum on WordPress.org](https://wordpress.org/support/plugin/send4/) or [open an issue on GitHub](https://github.com/Send4ai/send4-wordpress/issues). A security problem is the exception: please report it privately, as the [security policy](https://github.com/Send4ai/send4-wordpress/security/policy) describes, and not in the forum or an issue. It helps to include your site info: on **Tools → Site Health → Info**, select **Copy site info to clipboard**. Its Send4 part has the plugin version, the connection and the retry queue, and the copy leaves out your account name and client ID. The section on the screen shows both, so do not post a picture of it.

== Third-party libraries ==

The country picker bundles [intl-tel-input](https://github.com/jackocnr/intl-tel-input) 29.2.3 by Jack O'Connor, under the MIT licence. It is shipped unmodified in `public/lib/intl-tel-input/`, with its licence, and the unminified source sits next to the minified build. One image is renamed, `flags@2x.webp` to `flags-2x.webp`, because the plugin directory does not accept an "@" in a file name. Everything is served from your own site; nothing is loaded from a third-party host.

The file `utils.js`, which formats and checks the number, is a compiled build. It is Google's [libphonenumber](https://github.com/google/libphonenumber) (Apache License 2.0) with intl-tel-input's wrapper, compiled by Google Closure Compiler. The sources and the build script, at the version shipped:

* [Wrapper source](https://github.com/jackocnr/intl-tel-input/blob/v29.2.3/packages/core/src/js/utils.js)
* [Build script](https://github.com/jackocnr/intl-tel-input/blob/v29.2.3/scripts/build-utils.js) (`npm run build:utils` in that repository, which pulls libphonenumber in as a git submodule)

== Screenshots ==

1. SMS lead follow-up: an AI assistant texts a new form lead in about a minute and keeps the conversation going, asking your qualifying questions and booking a call. It writes its replies for that lead.
2. Send4's no-code flow builder: a WordPress form starts the flow, and Send message, Collect fields and Schedule appointment are cards you connect. The Test drawer runs it as a pretend lead.
3. Setting up a form in wp-admin: open the forms list from the dashboard, pick the field that holds the phone number, turn the form on and save.
4. On your site: a visitor chooses a country in the picker, the number is written with its country code and the form is sent. Then what Send4 does with the lead: the first text, the lead's answer, and an email. The replies are an illustration.
5. Two-way email: the AI assistant answers an email lead, asks your questions and offers a call. The conversation is an illustration.
6. Outbound: an SMS campaign in Send4, with the AI assistant handling the replies and booking calls.
7. Your own AI assistant, connected to Send4 over MCP: ask it for the flow behind a WordPress form, and it saves one as a draft for you to switch on. The window is an illustration.
8. Send4 → Dashboard: where submissions ended up in the last 30 days, and the counts for each form.
9. Analytics in Send4: conversations, replies, details collected and calls booked, and the card at which conversations stop. The figures are an illustration.

== Changelog ==

= 0.3.0 =
* Works with four more form plugins: Fluent Forms (5.0 or later), Forminator (1.45 or later), Ninja Forms (3.4 or later) and Formidable Forms. Their forms are listed under Send4 → Forms & Triggers and are set up like any other: pick the field that holds the phone number and enable the form.
* The phone number check and the country picker work on their forms too. Where a field has a format or a mask of its own that cannot hold a country code, such as a Forminator phone field set to National, a Fluent Forms Mask Input, a Ninja Forms input mask or a Formidable custom format, the form plugin's setting wins and the Send4 log says which check is off and why.
* Only a finished submission is sent. Spam, saved drafts, abandoned and unpaid entries, builder previews and imports are left out. A Forminator form paid through Stripe Checkout is sent once the payment is confirmed, and a Formidable Save and Continue draft when the visitor finishes it.
* Choices picked in a Forminator form arrive as their labels, and files uploaded through Forminator or Formidable arrive as links to the file.
* The plugin directory listing has a video.

= 0.2.3 =
* The plugin is now called "AI SMS & Email Lead Follow-up for Contact Forms by Send4" in the directory and on the Plugins screen.
* Tools → Site Health now reports on Send4. Two tests say whether this site is connected, and whether form submissions are stuck on their way to Send4: waiting with nothing sending them, which usually means WP-Cron is not running, or never delivered. Nothing is sent to Send4 to produce them.
* Site Health's Info tab has a Send4 section with what a support request needs: the plugin version, the connection, the retry queue and which form plugins are active. Copying the site info leaves out your account name and client ID.
* The Send4 screens are tidier: checkboxes line up with their labels, cards are evenly spaced, and the Flows listening card on the dashboard no longer runs to its border.
* Fixed: when the phone field sits inside its label, the way Contact Form 7's default form writes its fields, choosing a country in the picker opened the list of countries again, and a click on the label opened the list instead of the field.
* The plugin directory has a new description and banner, an animated icon, and nine new screenshots. Four are animated: the text conversation, setting up a form, a visitor sending one, and your own AI assistant building a flow. Four are about Send4 itself: the flow builder, an email conversation, a campaign and its analytics.
* Fixed: a password field added to a Contact Form 7 form by an add-on was sent with the other fields. It is left out now, as password fields of the other form plugins already were, and the mapping screen says which fields are never sent.
* Fixed: a submission that cannot be written as JSON is reported as a failure on this site, and is neither sent nor put on the retry queue, where it could never succeed.
* Fixed: connection details saved in an unexpected shape no longer break the Connection screen, and a response that repeats the Retry-After header no longer raises a PHP warning.
* Site Health's copy of the Send4 address leaves out a username and password, if the address has them.

Older releases are listed in `changelog.txt` in the plugin folder.

== Upgrade Notice ==

= 0.3.0 =
Adds Fluent Forms, Forminator, Ninja Forms and Formidable Forms: their forms can now be set up under Send4 → Forms & Triggers. Nothing changes for the forms you already use.
