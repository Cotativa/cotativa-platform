<?php

// Official MIT MailChecker blacklist, split into <1MB immutable source files
// for compatibility with Cotativa One-Click and GitHub Contents API.
return array_replace(
    require __DIR__.'/blacklist_part_1.php',
    require __DIR__.'/blacklist_part_2.php',
    require __DIR__.'/blacklist_part_3.php'
);
