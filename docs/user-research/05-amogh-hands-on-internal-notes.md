# Hands-On Dev-Site Testing Notes (Internal Roles)

**Tester:** Amogh Agarwal  
**Date:** 30 December 2026  
**Site tested:** `https://development.shapepolicy.au` (`v0.4.0`)  
**Method:** Tried each internal workflow directly by hand — adding real government records via `/evidence/add`, inspecting `/evidence/bulk`, reviewing drafts on `/admin/content/evidence-review`, and checking `/admin/config/system/policy-evidence-interface-settings`.

---

## 1. Editor's Assistant Experience (`/evidence/add` & `/evidence/bulk`)
- **Real WAF failure encountered:** Tried ingesting an official Australian Parliament House PDF URL (`https://www.aph.gov.au/-/media/05_About_Parliament/52_Sen/523_PPP/2023_Australian_Constitution.pdf`).
  - Result: `Failed to fetch URL: Client error: GET ... resulted in a 403 Forbidden response: <html><head><title>WAF Block Page </title></head>...`
  - `Extracted Front-Matter Text` ended up blank (`No extracted text stored on this draft`) and raw HTML was dumped into `Ingest & Review Notes`.
- **Where I had to guess:**
  - Hard to know what to enter for **verifying or updating `dc.rights`** and how **Licence/Rights** differs from **Collection / Source Group**.
- **What slowed me down:**
  - Having to keep typing fields manually instead of the uploaded/fetched document being automatically read and pre-filling the Dublin Core fields.
- **What would make it easier:**
  - **Automatic fill-up of fields** directly from the document's content/metadata so almost no fields need to be typed by hand — plus a plain-English WAF fallback message telling the assistant to download and upload the PDF manually to enrich the draft.

## 2. Reviewer Experience (`/admin/content/evidence-review` & `{nid}`)
- **What worked:**
  - The **`State`** column clearly distinguished between `draft` and `needs_review`.
  - **`Date`** and **`Language`** were easy to verify.
- **What was hard to verify:**
  - Could **not** clearly verify the **summary** or **copyright/licence** from the review layout (*"maybe copyright was the publisher?"* — unclear distinction between publisher and reuse rights).
- **UI & presentation issues:**
  - The **Source & Extracted Text** panel looked raw/messy and could be formatted much more neatly.
  - The **Dublin Core fields** table could be presented more clearly, and the overall review UI needs visual polish.

## 3. Editor Experience (`/admin/config/system/policy-evidence-interface-settings` & Bulk Oversight)
- **Non-technical barrier:**
  - Even as a developer, many settings and technical labels on the Settings page are hard to understand; a **non-tech-savvy Managing Editor** would be confused.
  - Needs **simpler language** and a **short inline guide / glossary right on the page** explaining each setting and term.
- **Bulk management blind spots:**
  - When dealing with bulk records, there is **no instant way to see which specific field is missing on which record** to cross-verify quickly.
  - Hard to add bulk documents cleanly and **hard to sort/filter them** right now in the queue.
  - Could not find dedicated **bulk data options/controls** on the Settings page.
