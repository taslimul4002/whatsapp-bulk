<?php

namespace App\Support;

class Permissions
{
    public const Dashboard = 'dashboard.view';

    public const Contacts = 'contacts.view';

    public const Broadcasts = 'broadcasts.manage';

    public const BroadcastActivity = 'broadcasts.activity.view';

    public const Inbox = 'inbox.manage';

    public const Pipelines = 'pipelines.manage';

    public const Flows = 'flows.manage';

    public const Templates = 'templates.manage';

    public const Translations = 'translations.manage';

    public const Settings = 'settings.view';

    public const All = [self::Dashboard, self::Inbox, self::BroadcastActivity, self::Contacts, self::Broadcasts, self::Templates, self::Translations, self::Settings, self::Pipelines, self::Flows];
}
