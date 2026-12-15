<?php

return [
    // Whether the page gets an entry in Vito's main navigation and in the menu of every server, and opens inside
    // Vito's layout. Vito has no hook for this, so a small script is added to its pages. Set to false to keep
    // Vito's pages untouched; the page stays reachable at /ssh-access and from the Features of every server.
    'vito_navigation' => true,

    // How many entries of the audit trail the page and the API show at most.
    'audit_entries' => 300,

    // Whether uninstalling the plugin also drops its tables, the audit trail included. The keys on the servers
    // stay where they are either way.
    'drop_tables_on_uninstall' => false,
];
