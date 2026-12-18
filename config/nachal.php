<?php

/*
| Choices offered in the app. Keys are stored in the database, labels are
| what people see. Phones pick up changes on their next sync.
*/

return [

    'genders' => [
        'male' => 'Male',
        'female' => 'Female',
    ],

    /*
    | How two people in the church are related. The key says what the relative
    | is to the member; "inverse" is what the member is to the relative. The label
    | shown depends on the relative's gender ("spouse" shows as Husband or Wife).
    | "close" ones are listed first in the app.
    */
    'relatives' => [
        'spouse' => ['inverse' => 'spouse', 'male' => 'Husband', 'female' => 'Wife', 'close' => true],
        'parent' => ['inverse' => 'child', 'male' => 'Father', 'female' => 'Mother', 'close' => true],
        'child' => ['inverse' => 'parent', 'male' => 'Son', 'female' => 'Daughter', 'close' => true],
        'sibling' => ['inverse' => 'sibling', 'male' => 'Brother', 'female' => 'Sister', 'close' => true],
        'grandparent' => ['inverse' => 'grandchild', 'male' => 'Grandfather', 'female' => 'Grandmother', 'close' => false],
        'grandchild' => ['inverse' => 'grandparent', 'male' => 'Grandson', 'female' => 'Granddaughter', 'close' => false],
        'aunt_uncle' => ['inverse' => 'niece_nephew', 'male' => 'Uncle', 'female' => 'Aunt', 'close' => false],
        'niece_nephew' => ['inverse' => 'aunt_uncle', 'male' => 'Nephew', 'female' => 'Niece', 'close' => false],
        'cousin' => ['inverse' => 'cousin', 'male' => 'Cousin', 'female' => 'Cousin', 'close' => false],
        'parent_in_law' => ['inverse' => 'child_in_law', 'male' => 'Father-in-law', 'female' => 'Mother-in-law', 'close' => false],
        'child_in_law' => ['inverse' => 'parent_in_law', 'male' => 'Son-in-law', 'female' => 'Daughter-in-law', 'close' => false],
        'sibling_in_law' => ['inverse' => 'sibling_in_law', 'male' => 'Brother-in-law', 'female' => 'Sister-in-law', 'close' => false],
        'guardian' => ['inverse' => 'ward', 'male' => 'Guardian', 'female' => 'Guardian', 'close' => false],
        'ward' => ['inverse' => 'guardian', 'male' => 'Ward', 'female' => 'Ward', 'close' => false],
    ],

    /*
    | Who can sign in. Administrators add workers and change the directory. Workers see the
    | whole church. Ministry leaders see only the members of the ministries they lead: nothing
    | about anyone else reaches their phone.
    */
    'roles' => [
        'admin' => 'Administrator',
        'worker' => 'Worker',
        'leader' => 'Ministry leader',
    ],

    /*
    | What an administrator can let each worker do, besides looking people up.
    | Administrators can always do all of it. "default" is switched on for new
    | workers. Deleting members, ministries, titles and attendance lists stays
    | with administrators. Which attendance lists a worker marks isn't a switch: an
    | administrator assigns them to mark services and churches (Settings, Services and churches).
    */
    'permissions' => [
        'edit_members' => [
            'label' => 'Add and edit members',
            'hint' => 'Including photos and family links. Only administrators delete people.',
            'default' => false,
        ],
        'send_messages' => [
            'label' => 'Send text messages',
            'hint' => "Texts go from the church's SMS account, and each one costs credit.",
            'default' => false,
        ],
        'manage_ministries' => [
            'label' => 'Manage ministries, titles and areas',
            'hint' => 'Add and rename ministries, titles such as Reverend, and areas such as Adenta. Only administrators delete them.',
            'default' => false,
        ],
        'archive_members' => [
            'label' => 'Archive and bring back members',
            'hint' => 'Take people off the lists when they stop coming, move away or pass away. They can be brought back.',
            'default' => false,
        ],
        'keep_open' => [
            'label' => 'Keep attendance open longer',
            'hint' => 'When a service runs late, or to fix a list after it closed. Only for the services and churches they mark.',
            'default' => false,
        ],
    ],

    /*
    | What an administrator can let each ministry leader do, for the members of their own
    | ministries only. Every leader can look up their members and write follow-up notes.
    */
    'leader_permissions' => [
        'take_attendance' => [
            'label' => 'Take attendance at their ministry meetings',
            'hint' => 'At services, they mark only where an administrator assigns them to mark.',
            'default' => true,
        ],
        'edit_members' => [
            'label' => "Change their members' details",
            'hint' => 'Phone numbers, photos, titles and family.',
            'default' => false,
        ],
        'add_members' => [
            'label' => 'Add new people',
            'hint' => 'Someone they add goes into a ministry they lead.',
            'default' => false,
        ],
        'send_messages' => [
            'label' => 'Send texts to their members',
            'hint' => "Texts go from the church's SMS account, and each one costs credit.",
            'default' => false,
        ],
        'keep_open' => [
            'label' => 'Keep attendance open longer',
            'hint' => 'For the services and churches they are assigned to mark: when one runs late, or to fix a list after it closed.',
            'default' => false,
        ],
    ],

    // Why someone was archived. The key is stored; the label is shown.
    'archive_reasons' => [
        'stopped' => 'Stopped coming',
        'moved' => 'Moved away',
        'other_church' => 'Joined another church',
        'died' => 'Passed away',
        'other' => 'Another reason',
    ],

    // Offered as one tap when writing a follow-up note. People can type their own too,
    // and anything typed before is offered again.
    'note_reasons' => [
        'Sick',
        'Travelled',
        'Working on Sundays',
        'Family matters',
        'Bereaved',
        'Moved away',
        'No answer',
        'Will come on Sunday',
    ],

    // Country code for local phone numbers (ones typed starting with 0).
    // 233 is Ghana. Numbers typed with + or 00 work from any country.
    'phone_country_code' => env('NACHAL_PHONE_COUNTRY_CODE', '233'),

    /*
    | Attendance. An administrator sets up the services and churches in the app.
    | Someone is listed under "Not seen lately" when they haven't been to anything
    | for this many weeks AND missed at least this many recorded services of their
    | own, so a Sunday nobody recorded doesn't count against anyone. "missed_text"
    | is the message offered for reaching out to them by text or WhatsApp; {name}
    | becomes their first name.
    */
    'missing_after_weeks' => 3,
    'missed_text' => "Hello {name}, we've missed you at Nachal Cathedral these past few weeks. We hope you're well, and we'd love to see you on Sunday. God bless you.",
    // How far back phones keep attendance (older lists stay on the server).
    'attendance_days_on_phone' => 400,
    // For a service or church with set times: how many minutes before it starts marking opens.
    // It closes at the end time, unless someone allowed keeps the list open longer.
    'marking_opens_before' => 60,

    /*
    | Text messages, sent through SMSOnlineGH (smsonlinegh.com). The API key goes
    | in .env as SMSONLINEGH_API_KEY. The sender ID must be approved in the
    | SMSOnlineGH account first; it is at most 11 letters and digits.
    | NACHAL_SMS_DRIVER=log writes texts to storage/logs instead of sending them,
    | for trying the app out without spending credit.
    */
    'sms' => [
        'driver' => env('NACHAL_SMS_DRIVER', 'smsonlinegh'),
        'sender' => env('NACHAL_SMS_SENDER', 'NACHAL CATH'),
        // The longest message allowed, in texts per person.
        'max_parts' => 6,
        // Birthday texts go out at this time each day (24-hour clock, server time),
        // and again at the retry time for anyone the first run missed.
        'birthday_time' => '07:00',
        'birthday_retry_time' => '12:00',
        'birthday_text' => 'Happy birthday, {name}! Everyone at Nachal Cathedral thanks God for you today. Have a blessed year.',
    ],

    // Longest side of a stored member photo, in pixels.
    'photo_max_size' => 800,

    /*
    | The app's own backup (php artisan nachal:backup, see App\Support\Backups). The scheduler runs it every
    | night at this time (24-hour clock, server time). Administrators see when the last one was made on the
    | Settings page. The copies go in storage/app/backups unless NACHAL_BACKUP_PATH names another folder,
    | which must be outside storage/app/private, where the photos are.
    */
    'backup' => [
        'time' => '02:00',
        'path' => env('NACHAL_BACKUP_PATH'),
        // Each night's copy of the database is kept this many days; of the photos, the newest few copies.
        'keep_days' => 30,
        'keep_photo_copies' => 4,
        // The program that copies a MySQL or MariaDB database. Found by itself: mariadb-dump, else mysqldump.
        'dump_tool' => env('NACHAL_BACKUP_DUMP_TOOL'),
        // Which database connection to copy: the app's own unless this is set.
        'connection' => null,
    ],

];
