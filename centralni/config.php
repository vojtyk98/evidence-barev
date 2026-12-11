<?php
// Nastavení aplikace Evidence barev (centrální verze).
// Upravte jen v případě potřeby, výchozí hodnoty fungují bez změn.
return [
    // Složka s databází. Musí do ní mít webový server právo zápisu.
    // Doporučení: přesunout ji MIMO veřejnou webovou složku, např. '/var/lib/evidence-barev' nebo 'D:\\Data\\evidence-barev'.
    'data_dir' => __DIR__ . '/data',

    // Kam ukládat automatické denní zálohy databáze (např. síťový disk / NAS).
    'backup_dir' => __DIR__ . '/data/backups',

    // Kolik denních záloh ponechat.
    'backup_keep' => 30,

    // Jak dlouho zůstane uživatel přihlášený (dny).
    'session_days' => 90,

    // true jen pokud server stojí za reverzní proxy, která nastavuje hlavičku X-Forwarded-Proto.
    'trust_proxy' => false,
];
