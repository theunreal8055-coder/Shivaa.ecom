# DEPLOY v254 — DPDP Compliance Fix (Age Gate + Consent)

**Version:** v254 (live v253 → v254)
**Date:** 24 Nov 2026
**Zip:** `shivaa-update-v254.zip` (11 files, 610 KB)

## What was fixed (from the DPDP warning video)

### 1. Age gate — 18+ only (was MISSING on live v253)
- **Registration:** New Date of Birth field + "I am 18 or older" checkbox + Terms/Privacy consent checkbox. Submit stays disabled until OTP verified + DOB entered + both boxes ticked.
- **Backend:** `/api/auth/register` now REQUIRES `dob`, `ageConfirmed`, `termsAccepted`. Server validates age ≥ 18 (crafted requests cannot dodge it). Under-18 → clear error: "ask a parent or guardian to shop with you."
- **Consent record:** Every new user row now stores `consent: {at, policy: v254, ageVerified: true, dob}` — proof consent was taken before processing.
- **Guest checkout:** New "I confirm I am 18 or older" checkbox above Place Order. Backend `/api/orders` rejects guest orders without `ageConfirmed`.

### 2. Secret keys in frontend — CHECKED, already safe ✅
- No hardcoded `sk_` / API keys in `js/app.js`. `/api/pay/config` exposes only booleans (`ready`, `test`), never secrets. No change needed.

### 3. Tracking without consent — CHECKED, already safe ✅
- No Google Analytics / Hotjar / session-replay on the site. Privacy page already states "No third-party advertising trackers." No change needed.

### 4. Cancel / delete account — CHECKED, already exists ✅
- "Privacy & my data" → delete-account page + `/api/auth/delete-account` already live. No change needed.

### 5. Privacy Policy updated
- New section **"2A · Age gate — 18+ only"**: explains DOB + 18+ verification, no minors' accounts, parental-consent rule, and how to report a minor's data for erasure.
- **Breach section strengthened:** explicit commitment to notify the Data Protection Board + every affected user without delay, with what happened and what is being done.

## Files changed
- `cms/api.php` — register age validation + consent record + guest-order age check + rel 254
- `cms/js/app.js` — registration form (DOB + 2 checkboxes) + submit validation + checkout 18+ checkbox + privacy sections
- `cms/index.html` — version stamps 254
- `cms/sw.js` — shell v254

## Deploy steps (Hostinger)
1. hPanel → File Manager → `public_html` → Upload `shivaa-update-v254.zip` → Extract (overwrite YES)
2. Verify: `https://shivaa.in/api/version` → must show `rel: 254`, `matched: true`
3. Test: register WITHOUT ticking 18+ → blocked with clear message
4. Test: register with DOB under 18 → blocked
5. Test: guest checkout without ticking 18+ → blocked
6. Check `#/privacy` → section "2A · Age gate — 18+ only" visible

## Note
Existing accounts (created before v254) are unaffected — the gate applies to new registrations only. No database migration needed.
