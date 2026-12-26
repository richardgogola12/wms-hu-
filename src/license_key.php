<?php
declare(strict_types=1);
/**
 * Verejný kľúč, ktorým WMS overuje licenčné kódy a odpovede licenčného
 * portálu. Verejný kľúč je bezpečné zverejniť – licenciu ním vyrobiť
 * nemožno. Súkromný kľúč je len na licenčnom portáli predajcu a v kóde
 * WMS ani v repozitári nikdy nie je.
 */
const WMS_LICENSE_PUBLIC_KEY = <<<'PEM'
-----BEGIN PUBLIC KEY-----
MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAxn7UaYwuV1ovBY9KAyY0
MYrzH4M9T+vPtkMD0+jsC7cTUB0oBB/4pXCHvo84jZJA1y68MFCdOrVwInkfSYDT
jIPLOiYJFSxhEj7Syvm2wBjSC0luDmT8J/gmgAvhfXRzERl+1INppRgnjHJJ1dYb
GbwMXV0DSqTCF8boopRN7HAYH7XNbbQeJN0yQrCMBziaUiKArgmShemoojmpZa8X
r05/+3sKSRk+eBn4SvsVUT7lTslD/Zakq1K4SEWVWFSn1MZRovsTgCgeOXywmwPE
Gizc/9pKKzK9ruqFIOJz6EoJVuJMKgvG+zG8lVSNgeBGa4e6pmuUBg0wCgXC4BqW
fQIDAQAB
-----END PUBLIC KEY-----
PEM;
