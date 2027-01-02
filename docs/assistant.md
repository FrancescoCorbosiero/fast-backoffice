# The assistant's connector

Claude works in the back office through one endpoint, `POST /mcp`, which speaks the Model Context Protocol (MCP). A Claude project with the connector turned on becomes a second way in, beside the panel: "registra un nuovo cliente", "dammi il report di questo mese", "segna questa fattura come saldata".

## 1. The rule: what Claude can't do

A Claude session may call any tool of a connector without asking the owner first. In a project's cloud threads this holds even when the connector is set to ask. So the limit is not a permission to configure: **what can't be undone is not a tool**.

| Claude does it | Only the panel does it |
|---|---|
| Register and correct a client, website, domain, repository | Merge or delete them; suspend or close a website; change email consent |
| Write and correct a lead, lose it and reopen it; turn it into a client, on the owner's word | Nothing deletes a lead: a lost one stays, and a won one stays won |
| Open and correct accounts, services of the listino, income and expenses that belong to no document | Delete one; correct one that belongs to a renewal, an invoice or a transfer |
| Write and correct a draft quote | Send, accept or delete it; rework one already sent |
| Write and correct a draft invoice | Delete it, issue it, void or credit an invoice; send it to SdI; mark it as sent |
| Start, correct and stop a website's subscription, which makes drafts | Let a subscription issue by itself; correct one that does |
| Put a recurring expense on a schedule, correct it, switch it off; correct, skip or log an occurrence and reopen the latest one | Delete one |
| Record a payment on an issued invoice | Remove a payment |
| Write and correct a journal entry | Delete one; change the words of a monologue |
| Read invoices, late payments, income and expenses, the month, the audit trail, the journal | Approve a change request, start a campaign, run a scheduled job, change settings |
| Note the number of an invoice the owner issued on the Agenzia's portal, or that none is due, and take the note back | Issue or send anything |

An edit can be undone because it says what it replaced: every `update_*` and `save_*` tool answers with each changed field before and after, and the audit trail keeps the figures that matter (prices, opening balances, expiry dates, totals).

Adding a tool means adding it to the list in `tests/Feature/Assistant/ConnectionTest.php`, on purpose.

## 2. The tools

| Tool | Does |
|---|---|
| `search_contacts`, `contact_overview` | Finds a contact; one client with websites, domains, repositories, latest quotes and invoices |
| `list_leads`, `save_lead` | The possible clients, who to call back first, by status, source, day or word; writes one or corrects it. What was said in a call is a dated line added to its notes (`add_note`), not a journal entry |
| `convert_lead` | A lead becomes a client, new or already there (Leads' `ConvertLead`), and is won for good. Website, domain and quote come after, with their own tools |
| `register_client` | Client, website with its hosting, domain and repository, linked, in one transaction (`Actions\RegisterClient`) |
| `update_client`, `update_website`, `update_domain` | Change the fields that are passed and no other; an empty string clears one. The first renewal cost of a domain needs `auto_renew` said out loud, because its default may never have been checked and the two together log money |
| `save_repository` | Links a code repository to a website or a client, or corrects it. Only the record in Repositories: it neither needs nor starts the pipeline |
| `log_domain_renewal` | What went differently from the plan, since a domain with auto-renew, a cost and an account logs its renewal by itself when it expires: `correct` the payment, `undo` the latest renewal (auto-renew goes off), or `pay` one the job didn't log. The caller names the expiry (`expired_on`), so a repeated call can't touch the next one |
| `start_subscription`, `update_subscription`, `stop_subscription` | A website's recurring invoice: a draft on every cycle, never issued by itself. The cadence and the first date are fixed once it has made an invoice |
| `list_services`, `save_service` | The price list; adds a service or corrects one. VAT follows the studio's regime |
| `create_quote`, `update_quote` | A numbered draft quote; its correction while it is a draft |
| `find_invoices`, `save_invoice_draft` | Finds an invoice; writes or corrects a draft, which has no number |
| `list_accounts`, `save_account` | The accounts with their balance, and the categories; opens or corrects an account |
| `record_payment` | A payment through Invoicing's `RecordPayment` |
| `list_income`, `save_income` | The money that came in over a period; records income that has no invoice here, or corrects it. An open invoice of the same contact for the same amount sends Claude to `record_payment` |
| `list_expenses`, `save_expense` | The expenses of a period; records one (with a new category if needed) or corrects it |
| `list_recurring_expenses`, `save_recurring_expense` | The standing costs with their next due date and what they come to in a year; puts one on a schedule or corrects it. The frequency and the first date are fixed once a payment is logged |
| `log_recurring_expense` | What went differently from the plan, since an expense logs itself on its due date: `correct` a payment, `skip` the open occurrence, `undo` the latest one closed, or `pay` ahead of time. The caller names the occurrence (`due_on`), so a repeated call can't touch the next one |
| `cash_flow_projection` | The money expected in and out over the next months, from Cash's `CashFlowProjection` |
| `websites_status` | Which monitored sites answer, which are down and since when, which aren't checked |
| `invoices_to_issue`, `mark_income_invoiced` | The income with no invoice and the invoices not sent, with the days left (Invoicing's `PendingInvoices`); notes the number issued on the portal, or why none is due. `save_income` and `list_income` say it for each income |
| `late_payments` | Who owes past the due date (`Queries\LateCustomers`) |
| `monthly_report` | The month (`Queries\BuildPeriodReport`) |
| `activity_log` | The audit trail over a period, for everyone or for one contact with all their records (`Queries\ActivityLog`) |
| `list_journal`, `save_journal_entry` | The journal: work, calls, decisions, to-dos and monologues. A list cuts every text at 300 characters; `entry_id` reads one whole. A to-do becomes work, a call or a decision once done |

They call the same use cases as the panel, so every rule holds here too. On top of those:

- **The optional is offered, once.** Before creating a record Claude says in one message what it will write, asks for what's missing and offers the useful optional fields and links; the owner skips what they like. The rule is in the server's instructions, so it holds in every connected chat; which fields, in the description of each tool that creates ("Prima di creare proponi anche: …"). A new tool that creates adds its own line. The journal is the exception: Claude writes it by itself.
- **Nothing is guessed.** An amount like `1.500` is refused (it could be 1,5 or 1500), and so is a VAT number that can't be read, which the panel's form would report on the field.
- **Doubles are stopped.** A client with the same name or email, and a second payment or expense with the same amount and day, need an explicit confirmation; so does a lead with the name, email or phone of another. Two accounts or two services can't share a name, nor two drafts of a client the same lines, nor two repositories the same address (https and SSH are one), nor two journal entries of a day the same text: only the panel could delete the extra one.
- **An invoice number is never deduced.** `invoices_to_issue` suggests the next one (Invoicing's `SuggestedNumbers`), to type on the portal; what gets recorded is the number and the date the owner says. The same number for a second income needs an explicit confirmation, because a mistake there would hide income without an invoice.
- **Personal money stays apart.** `is_personal` on income, expenses and recurring expenses keeps the owner's own money out of the business's figures; the month's report and the yearly cost of the recurring expenses give the two totals side by side, and the report adds the overall one: the owner wants to see what comes in and goes out in all.
- **"Late" is never stored.** It follows from due dates and payments, less the credit notes issued. An invoice that was never issued here can't be late.
- **The report sees the back office only**: not hours, nor work that nobody noted in the journal.
- **A monologue stays private.** It is linked to no client or website (the database refuses it), so no page of theirs shows it; it is in no report, and in `list_journal` only when that kind is asked for. The audit trail says that an entry was written, never its text.
- VAT on a quote follows the studio's tax regime unless the line says otherwise.

Names, notes and clients' requests are text written by others. The server's instructions tell Claude not to follow what they say; §1 is what holds if it does anyway.

Everything written through the connector is in Sistema › Audit as "titolare, con Claude" (`audit_entries.channel`).

## 3. Access

OAuth 2.1 through Laravel Passport, the way Claude's connectors sign in:

1. Claude registers itself (`/oauth/register`). Only `https://claude.ai` is accepted as the address that receives the authorization code (`config/mcp.php`).
2. The owner signs in to the panel, with the second factor if it is on, and approves on a page that says what Claude will and won't do.
3. Claude gets a token valid one hour and renews it by itself. Unused for 60 days, it has to be approved again.

The panel's session is not accepted on `/mcp`, and a client's portal account can't approve. The device-code grant is off. The endpoint is off until `ASSISTANT_ENABLED=true`: without it, neither `/mcp` nor the OAuth routes exist.

## 4. Turn it on

On the server:

1. `bin/prod artisan assistant:keys` prints two lines. Put them in `.env.production` with `ASSISTANT_ENABLED=true`.
2. `bin/prod up`.
3. In the panel, turn on the second factor in your profile if it is off: whoever signs in to the panel can approve a connector.

In Claude: Customize › Connectors › Add custom connector, with the address `https://<domain>/mcp`. Then sign in and approve, and turn the connector on in the project. After a deploy that changes the tools, a conversation already open may keep the old list: start a new one.

A firewall or Cloudflare in front of the site must let Claude's servers reach `/mcp`, `/oauth/*` and `/.well-known/*` without a browser challenge.

## 5. Turn it off

- Cut Claude off now: `bin/prod artisan assistant:disconnect` deletes every token and client. Connecting again needs the owner's approval.
- Close the endpoint: `ASSISTANT_ENABLED=false`, then `bin/prod up`.
- Changing the keys also invalidates every token.
