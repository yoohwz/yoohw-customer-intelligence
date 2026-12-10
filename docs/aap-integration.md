# Advanced Accounts Premium profile summary

CIT optionally renders Advanced Accounts information in the customer profile side column.
It reads `WCAAP_Customer_Summary::read()` version 2 at request time. Summary data is
not persisted, exported, scored or segmented. Existing generic
Extensions facts/query contracts are unchanged.

A unique persisted CRM `wp_user_id` link, an existing WordPress user, `manage_woocommerce` and `edit_user` for that user are required. CRM IDs are never used
as WordPress IDs; email and phone are never used as fallback identity evidence. Missing,
deleted, ambiguous and stale links show no account data. Staff without WooCommerce management receive no panel. Absent/older AAP, inactive entitlement, invalid/mismatched responses and exceptions hide the panel. No diagnostic or stale account-data card is displayed.

AAP owns verification, effective Membership/source/term decisions and program state.
Missing or malformed verification is unknown. Loyalty evidence and unknown legacy terms
are labelled separately; profile approval, CRM value tiers and payment/entitlement are
not interchangeable. Only summary statuses, labels and source terms are displayed, never
application fields/snapshots, private notes, challenge material or credentials. Dates are
shown as supplied by AAP. Management links require existing AAP permissions and same-site
admin URLs; all changes remain on native AAP/WordPress screens.

The integration requires the coordinated AAP summary API; it deliberately does not probe
private AAP metadata when the API is unavailable. It creates no schema, job, migration,
account link or new account-management endpoint. Account discovery, filters and
automation are outside this integration.

`tests/integration/test-aap-integration.php` exercises real WordPress users/capabilities,
CRM links and the rendered profile with a narrow AAP provider stand-in in both owned
HPOS modes. The AAP repository tests its real summary producer and no-write semantics.
These cases do not prove every theme/version or a live commercial licensing provider.

## Availability and presentation

AAP's v2 `features` map is required: `email_verification`, `phone_verification`,
`membership`, `program` are strict booleans. Only true sections are rendered; false
sections and their management links stay hidden even if legacy payload data remains.
An all-false map hides the entire card. AAP owns enablement and local configuration
validation; CIT does not inspect provider settings or credentials. Unknown verification
for an enabled channel remains unknown, never an invented successful status.

Verification uses labelled rows/status badges. Membership keeps effective/unknown/Loyalty
semantics, with keyboard-native expandable source terms. Program approval has its own
badge and native review link. Manage account appears once in the card header; only
applicable group links are shown. Existing profile colors/layout are reused with scoped,
wrapping CSS. No JavaScript, persisted UI state or new management flow is added.

## Customer profile activity

With the AAP version 1 milestone producer available on a single WordPress site, CIT
records successful email and phone verifications, program submissions, and paid AAP
Membership status observations. The first active observation and subsequent changes
for the same role appear in **Recent activity**, as does a confirmed Membership end.
The event timestamp reflects the time CIT observed it. Membership status describes
AAP order and subscription entitlement, independent of Loyalty. No past dates are inferred.

Capture and display each require a unique, persisted CRM link to an existing WordPress
user. A customer who has not yet been linked starts accruing events once linked. Staff
need `manage_woocommerce` and `edit_user` for the target to see these events, which are
excluded from the general Activity page, overview and event notifications.

CIT stores up to 50 milestones per WordPress user in private user metadata. A
Membership event also stores the role and its plain label. This storage stays private
when an older CIT version is loaded. An older-version Reset or removal of the original
CRM link invalidates its visibility. Reset, WordPress privacy tools, and user deletion
in the current version remove the corresponding milestones. A privacy erasure for an
exact CRM email alias also removes the milestones bound to that CRM profile. A reset
or temporary database failure makes an export retry. Canonical exports use the exact
original CRM profile and WordPress account pair. Contact
values, application contents, notes, proof material and order IDs are excluded. Capture
does not create or change a customer link. Events are limited to future observations
from the compatible AAP integration, and AAP and CIT can each run independently.
