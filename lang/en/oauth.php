<?php

return [
    'abilities' => [
        'read' => 'Read what you can see',
        'write' => 'Create and change what you can change',
        'destructive' => 'Delete what you can delete',
        'external' => 'Act outside :app for you, such as sending messages',
    ],
    'title' => 'Connect :client to :app?',
    'can' => ':client will be able to:',
    'tenant' => 'Only in :tenant.',
    'choose' => 'Choose the :plural it can use:',
    'all_tenants' => 'All my :plural',
    'no_tenants' => 'You have no :argument you can connect yet. Once you can use one, connect again.',
    'tenant_gone' => 'You can no longer connect that :argument. Start connecting again and choose another.',
    'not_member' => 'You cannot connect this address: it names nothing you are a member of. Check the URL you entered, or ask for access.',
    'tenant_unavailable' => 'You cannot connect ":tenant" now.',
    'redirect' => 'After you answer, you go to :host.',
    'local' => 'After you answer, you go back to an app on this device (:host).',
    'person' => 'Signed in as :person',
    'trust' => 'Continue only if you started connecting :client yourself, just now.',
    'allow' => 'Allow',
    'deny' => 'Deny',
    'refused' => 'This app cannot be connected to this address. Check the URL you entered.',
];
