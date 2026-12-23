<?php

// BE-CORE-22: when the email is unknown, the login endpoints still run password_verify() against
// this hash. Without it, an unknown email answers in ~0 ms and a registered one in ~200 ms (bcrypt
// cost 12), which lets anyone list registered emails by timing. Keep the cost equal to the cost used
// for real passwords (register, reset-password, change-password, register-owner).
const DUMMY_BCRYPT_HASH = '$2y$12$4cwo1M/zwKiV9FvbKX.J6ePsfnFC6tUG1ED9R3xgYLTCrYrbX.CBK';
