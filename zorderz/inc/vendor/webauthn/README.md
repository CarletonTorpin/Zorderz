# lbuchs/WebAuthn 2.2.0 (third-party)

The server half of WebAuthn (passkeys): it reads what a browser's `navigator.credentials` returns and checks it. The
theme uses it for one thing, `inc/class-zdz-passkey.php`: an account in Privacy View confirms its sign-in with a passkey
when an administrator requires it (Zorderz → Privacy View).

- **Where from:** <https://github.com/lbuchs/WebAuthn>, tag `v2.2.0`, commit `20adb4a240c3997bd8cac7dc4dde38ab0bea0ed1`.
- **Licence:** MIT, in `LICENSE` (Lukas Buchs; the CBOR and ByteBuffer parts Thomas Bleeker).
- **Changed:** no code. Three lines of `src/Binary/ByteBuffer.php` (its own `unserialize()` support, which nothing here
  uses) end in a `sentinel:allow` comment for this repository's change scanner. Every other file of `src/` is the tag's,
  byte for byte. The tag's own SHA-256 of that one file is
  `ffc0a9efec90b9744cb2c7e91653b3c57c4bda75fee48cd2c3b4a44583eb227a`. Its tests, demo and `composer.json` are left out.
- **Pinned:** `SHA256SUMS` lists every file's SHA-256, and `ZDZ_Passkey::LIB_SUMS` holds the same list. The theme checks
  every file against it before it loads the library. If one differs or is missing, or another copy of the library is
  already loaded, no passkey is checked: a held sign-in stays held, and nothing else on the site changes.
- **Used:** `processCreate()` and `processGet()` only, with a new object for each answer (the object keeps the last
  counter it saw), user verification required, the attestation format `none` only and no root certificates.
- **What the theme checks itself, beside the library:**
  - the origin, exactly (`https://` and the site's own host): the library accepts any host that ends in the site's id;
  - the key: P-256, or RSA of 2048 bits whose exponent is 65537. The library also reads other keys, and an RSA key whose
    exponent is 1 would need no private key at all;
  - any PHP warning the library raises is a refusal: it warns, rather than throws, for an algorithm or a curve point it
    does not know. A deprecation notice is not a refusal.

**Updating it:** replace `src/` with a newer tag's, put the three comments back, run `sha256sum` over its files into
`SHA256SUMS`, put the same sums in `ZDZ_Passkey::LIB_SUMS`, and run the passkey tests (`tests/unit/Passkey*Test.php`,
`tests/js/passkey*.test.mjs`).
