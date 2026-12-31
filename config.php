<?php

return [
    // Whether the page gets an entry in Vito's main navigation and in the menu of every server, and opens inside
    // Vito's layout. From Vito 4.4 on the entries are Vito's own; a small script added to its pages shows the number
    // and the frame (up to 4.3 it adds the entries, too). Set to false for neither; the page stays reachable at
    // /ssh-access and from the Features of every server.
    'vito_navigation' => true,

    // How many entries of the audit trail the page and the API show at most.
    'audit_entries' => 300,

    // Whether uninstalling the plugin also drops its tables, the audit trail included. The keys on the servers
    // stay where they are either way.
    'drop_tables_on_uninstall' => false,
];
