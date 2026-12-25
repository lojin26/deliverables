Bootstrap v5.3.3 — vendored locally on 2026-12-22.

Files
  bootstrap.min.css        left-to-right stylesheet, used for English
  bootstrap.rtl.min.css    right-to-left stylesheet, used for Arabic
  bootstrap.bundle.min.js  JavaScript bundle (includes Popper)

Why these are here rather than loaded from a CDN:
  1. Arabic needs the official RTL build; it is not interchangeable with the LTR one.
  2. The application must look right during a demonstration with no internet access.
     Loading Bootstrap from cdn.jsdelivr.net meant an offline demo rendered unstyled.

Licence: MIT (Copyright 2011-2024 The Bootstrap Authors). https://getbootstrap.com/

To update, download the same three files from
https://cdn.jsdelivr.net/npm/bootstrap@<version>/dist/ and replace them here.
