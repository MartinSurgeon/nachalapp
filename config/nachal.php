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

    // Who can sign in. Administrators add workers and change the directory.
    'roles' => [
        'admin' => 'Administrator',
        'worker' => 'Worker',
    ],

    /*
    | What an administrator can let each worker do, besides looking people up.
    | Administrators can always do all of it. "default" is switched on for new
    | workers. Deleting members, ministries, titles and attendance lists stays
    | with administrators.
    */
    'permissions' => [
        'take_attendance' => [
            'label' => 'Take attendance',
            'hint' => 'Mark who came to services and meetings.',
            'default' => true,
        ],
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
            'label' => 'Manage ministries and titles',
            'hint' => 'Add and rename ministries, and titles such as Reverend. Only administrators delete them.',
            'default' => false,
        ],
    ],

    // Country code for local phone numbers (ones typed starting with 0).
    // 233 is Ghana. Numbers typed with + or 00 work from any country.
    'phone_country_code' => env('NACHAL_PHONE_COUNTRY_CODE', '233'),

    /*
    | Attendance. The services offered first when starting a list (ministry
    | meetings are offered too). Someone is listed under "Not seen lately" when
    | they haven't been to anything for this many weeks AND missed at least this
    | many recorded services, so a Sunday nobody recorded doesn't count against
    | anyone. "missed_text" is the message offered for reaching out to them by
    | text or WhatsApp; {name} becomes their first name.
    */
    'gathering_titles' => ['Sunday service', 'Midweek service', 'Prayer meeting'],
    'missing_after_weeks' => 3,
    'missed_text' => "Hello {name}, we've missed you at Nachal Cathedral these past few weeks. We hope you're well, and we'd love to see you on Sunday. God bless you.",
    // How far back phones keep attendance (older lists stay on the server).
    'attendance_days_on_phone' => 400,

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

];
