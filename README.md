# Membership and client portal demo

A WordPress membership site with a client portal. Proofmark Print Club is a made-up print shop. This is a portfolio demo, not client work.

A business signs up, pays yearly, invites its team, and gets private file sharing, member guides and an AI chat that answers from those guides. When the plan lapses, all of that closes until it's paid again.

## Run it

You need [Node.js](https://nodejs.org/) 20 or newer.

```bash
npm start
```

Open http://127.0.0.1:9420. The first start downloads WordPress. No keys are needed. Payments are simulated and the chat gives labeled sample answers.

Demo logins are in `demo/seed.php`. They all use the password set near the top of that file.

| Login | What it shows |
|---|---|
| maya@aldercafe.example | Owner of a paid team |
| theo@aldercafe.example | Member of Maya's team |
| priya@birchbooks.example | Owner of a different paid team |
| sam@cedarcycles.example | Owner whose plan has ended |
| admin | The print shop. WordPress Playground's default login, password `password` |

Emails aren't sent. Read them under **Client Portal > Demo mailbox** as admin. That's also where invite links are.

`npm run reset` clears the data. `PORT=9500 npm start` uses another port.

## What works

- **Accounts and billing:** sign up, yearly plan, failed payment, cancel at year end, cancel now, pay again
- **Teams:** 5 seats, invites by email, remove a person or leave
- **Files:** uploads up to 200 MB with instructions, job status, files sent back by the shop, email to both sides
- **Guides:** members only, each one ticked or not for the AI chat
- **AI chat:** 15 questions a day per person and 200 a month per team, plus the chat plugin's monthly spending cap

## What has been tried with real keys

The automated tests use stand-ins for Stripe and Claude. These were also checked by hand against the real services, with test keys for Stripe:

- Paying on Stripe's own test page and getting the webhook back
- Opening Stripe's billing page and cancelling a plan
- A real Claude answer inside this portal

## Add Stripe test keys

Use test mode only. The plugin refuses live keys.

1. In the [Stripe Dashboard](https://dashboard.stripe.com/test/apikeys), switch to test mode and copy the **Secret key** (`sk_test_...`).
2. Run `cp keys.example.php keys.local.php`. Git ignores the new file.
3. Install the Stripe CLI with `brew install stripe/stripe-cli/stripe`, then run `stripe login`.
4. In a second terminal, run this and leave it open. It prints a webhook secret (`whsec_...`).

   ```bash
   stripe listen --events checkout.session.completed,customer.subscription.created,customer.subscription.updated,customer.subscription.deleted --forward-to http://127.0.0.1:9420/wp-json/client-portal/v1/stripe-webhook
   ```

5. In `keys.local.php`, remove the `//` from both Stripe lines and paste in the secret key and the webhook secret.
6. In Stripe's test mode, open [Customer portal settings](https://dashboard.stripe.com/test/settings/billing/portal) and save them once. **Manage billing** doesn't work until you do.
7. Stop the site with Ctrl+C and run `npm start` again. **Client Portal** in wp-admin should say "Connected with Stripe test keys."
8. Sign up as a new client and pay with card `4242 4242 4242 4242`, any future date and any CVC.

You don't need to create a product or price. Checkout sends them.

If `stripe listen` was closed when you paid, the membership stays closed. Start it again, find the event with `stripe events list --limit 10`, and send it again with `stripe events resend evt_...`.

For real AI answers, add a Claude API key to the `ATS_API_KEY` line in the same file.

## How files are protected

- Files are stored outside the website folder, under random names. No web address points at them. The plugin refuses to store files inside the website folder.
- Every download goes through one check: the shop, or a paid-up member of the team that owns the file.
- A file you can't open and a file that doesn't exist get the same "not found" reply.
- Only PDF, PNG, JPG, ZIP and STL are accepted. The contents are checked too, except for STL, which has no fixed marker.
- Files always download. They never open as a page on the site.

## How payments are checked

- Access opens only when a webhook with a valid, recent signature arrives. Coming back from the payment page isn't enough.
- With keys set, the plugin asks Stripe for the current plan on each webhook, so late or out-of-order events do no harm.
- Repeated events are ignored.
- The end date is checked on every page. A plan that stops renewing closes one day later, even if no webhook arrives.

Demo mode builds the same kind of signed events and sends them through the same code.

## Tests

```bash
npm test
```

This starts two throwaway sites, on ports 9421 and 9422, and takes about 3 minutes. It tries to reach another team's files, reuse invites, fake webhooks and get past the chat limits.

## What's where

| Folder | What it is |
|---|---|
| `plugin/` | The Client Portal plugin. Start with `includes/access.php`. |
| `theme/` | Small theme for the made-up shop |
| `demo/` | Sample data and the demo mailbox |
| `tests/` | Automated tests |

The chat is a separate plugin, [Ask This Site](https://github.com/aaronwsmith12/ai-integration), used unchanged. `npm start` uses a copy in `../ai-integration` if there is one, and downloads it if not.

## Limits

- It runs on WordPress Playground with SQLite. It hasn't been tested on a normal server with MySQL.
- There's no limit on login attempts and no email check at sign-up. Add both before using this for real.
- Uploads aren't scanned for viruses.
- The portal's page addresses (`/portal/`, `/join/`, `/login/`) are fixed. The demo creates those pages. On another site you'd make them by hand with the shortcodes in `demo/seed.php`.

## License

GPL-2.0-or-later
