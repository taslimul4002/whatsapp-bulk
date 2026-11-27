<?php

namespace App\Support;

class Permissions
{
    public const Dashboard = 'dashboard.view';

    public const Workspaces = 'workspaces.view';

    public const Contacts = 'contacts.view';

    public const Broadcasts = 'broadcasts.manage';

    public const BroadcastActivity = 'broadcasts.activity.view';

    public const Inbox = 'inbox.manage';

    public const Pipelines = 'pipelines.manage';

    public const Flows = 'flows.manage';

    public const Settings = 'settings.view';

    public const All = [self::Dashboard, self::Workspaces, self::Contacts, self::Broadcasts, self::BroadcastActivity, self::Inbox, self::Pipelines, self::Flows, self::Settings];
}
