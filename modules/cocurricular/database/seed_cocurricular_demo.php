<?php
/**
 * SMS 2 - Co-Curricular Module Fresh Example Data Seeder (CLI Only)
 *
 * Replaces all old example/test records strictly inside `cocurricular_db`
 * (never modifies `sms2_db` or any other module's database) with a clean,
 * cohesive, institution-ready Bestlink College of the Philippines (BCP) dataset
 * covering all 10 Co-Curricular submodules.
 *
 * Usage:
 *   C:\xampp\php\php.exe modules/cocurricular/database/seed_cocurricular_demo.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    exit("Forbidden. Run from CLI only.\n");
}

require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../includes/cocurricular-db.php';

cocurricularEnsureDatabaseSchema();

$main = db();
$cc   = cocurricularDb();
if (!$main || !$cc) {
    fwrite(STDERR, "ERROR: Failed to connect to databases.\n");
    exit(1);
}

// ---------------------------------------------------------------------------
// 1. Discover real active accounts in sms2_db.users (READ-ONLY)
// ---------------------------------------------------------------------------
$allUsers = $main->query(
    "SELECT id, username, email, full_name, role_key, student_id
     FROM users
     WHERE status = 'active'
     ORDER BY id ASC"
)->fetchAll(PDO::FETCH_ASSOC);

$byRole = [];
foreach ($allUsers as $u) {
    $rk = strtolower((string) ($u['role_key'] ?? ''));
    $byRole[$rk][] = $u;
}

$pickUser = static function (array $roles, int $index = 0) use ($byRole, $allUsers): array {
    $pool = [];
    foreach ($roles as $r) {
        if (!empty($byRole[$r])) {
            foreach ($byRole[$r] as $u) {
                $pool[] = $u;
            }
        }
    }
    if (isset($pool[$index])) {
        return $pool[$index];
    }
    return $pool[0] ?? $allUsers[0];
};

$osaUser   = $pickUser(['osa', 'superadmin'], 0);
$staffUser = $pickUser(['staff', 'osa'], 0);
$acadUser  = $pickUser(['acad_officer', 'osa'], 0);

// Faculty advisers (prefer explicit adviser accounts first, then panel/faculty)
$facultyPool = array_merge(
    $byRole['adviser'] ?? [],
    $byRole['faculty'] ?? [],
    $byRole['panel'] ?? []
);
// Prefer Dr. Ana L. Cruz as primary adviser #1 if present
usort($facultyPool, static function (array $a, array $b): int {
    $aAna = stripos((string) $a['full_name'], 'Ana') !== false ? 0 : 1;
    $bAna = stripos((string) $b['full_name'], 'Ana') !== false ? 0 : 1;
    if ($aAna !== $bAna) {
        return $aAna <=> $bAna;
    }
    return ((int) $a['id']) <=> ((int) $b['id']);
});
$adv1 = $facultyPool[0] ?? $osaUser; // e.g. Dr. Ana L. Cruz
$adv2 = $facultyPool[1] ?? $adv1;    // e.g. Dr. Roberto M. Santos
$adv3 = $facultyPool[2] ?? $adv1;    // e.g. Dr. Jose B. Tan
$adv4 = $facultyPool[3] ?? $adv2;    // e.g. Dr. Michelle Guevarra / Dr. Jobert Valentino

// Students (prefer Jhon Reoyan Acoymo as primary demo student #1 if present)
$studentPool = $byRole['student'] ?? [];
usort($studentPool, static function (array $a, array $b): int {
    $aPref = stripos((string) $a['full_name'], 'Acoymo') !== false ? 0 : 1;
    $bPref = stripos((string) $b['full_name'], 'Acoymo') !== false ? 0 : 1;
    if ($aPref !== $bPref) {
        return $aPref <=> $bPref;
    }
    return ((int) $a['id']) <=> ((int) $b['id']);
});

if (empty($studentPool)) {
    fwrite(STDERR, "ERROR: No active student accounts found in sms2_db.users.\n");
    exit(1);
}

$stu1 = $studentPool[0];
$stu2 = $studentPool[1] ?? $stu1;
$stu3 = $studentPool[2] ?? $stu2;

$stuSid = static function (array $u, string $fallback): string {
    $sid = trim((string) ($u['student_id'] ?? ''));
    return $sid !== '' ? $sid : $fallback;
};

$osaId   = (int) $osaUser['id'];
$staffId = (int) $staffUser['id'];
$acadId  = (int) $acadUser['id'];
$adv1Id  = (int) $adv1['id'];
$adv2Id  = (int) $adv2['id'];
$adv3Id  = (int) $adv3['id'];
$adv4Id  = (int) $adv4['id'];
$stu1Id  = (int) $stu1['id'];
$stu2Id  = (int) $stu2['id'];
$stu3Id  = (int) $stu3['id'];

$stu1Sid = $stuSid($stu1, 'S230000002');
$stu2Sid = $stuSid($stu2, 'S230000001');
$stu3Sid = $stuSid($stu3, 'S230000003');

echo "Resolved accounts (read-only from sms2_db.users):\n";
echo "  Administrator : #{$osaId} {$osaUser['full_name']}\n";
echo "  Staff         : #{$staffId} {$staffUser['full_name']}\n";
echo "  Acad Officer  : #{$acadId} {$acadUser['full_name']}\n";
echo "  Advisers      : #{$adv1Id} {$adv1['full_name']}, #{$adv2Id} {$adv2['full_name']}, #{$adv3Id} {$adv3['full_name']}, #{$adv4Id} {$adv4['full_name']}\n";
echo "  Students      : #{$stu1Id} {$stu1['full_name']} ({$stu1Sid}), #{$stu2Id} {$stu2['full_name']} ({$stu2Sid}), #{$stu3Id} {$stu3['full_name']} ({$stu3Sid})\n\n";

// ---------------------------------------------------------------------------
// 2. Purge ONLY old Co-Curricular example data inside cocurricular_db
//    (Preserves cocurricular_fcm_tokens and any non-cocurricular tables)
// ---------------------------------------------------------------------------
$tablesToClear = [
    'cocurricular_notifications',
    'volunteer_hour_logs',
    'volunteer_opportunities',
    'interclub_messages',
    'interclub_recipients',
    'interclub_threads',
    'club_budget_items',
    'club_budget_requests',
    'club_achievement_recipients',
    'club_achievements',
    'club_activity_logs',
    'club_election_votes',
    'club_election_candidates',
    'club_election_positions',
    'club_elections',
    'club_event_attendance_records',
    'club_event_attendance',
    'club_event_participants',
    'club_events',
    'club_announcements',
    'club_membership_applications',
    'club_officers',
    'clubs',
];

$cc->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach ($tablesToClear as $tbl) {
    $cc->exec("TRUNCATE TABLE `{$tbl}`");
}
$cc->exec('SET FOREIGN_KEY_CHECKS = 1');
echo "[1/10] Cleared old example records across 23 Co-Curricular tables.\n";

// Date helpers anchored around today so events/deadlines always look fresh & realistic
$today = new DateTimeImmutable('today');
$d = static fn (string $rel): string => $today->modify($rel)->format('Y-m-d');
$dt = static fn (string $rel, string $time = '09:00:00'): string => $today->modify($rel)->format('Y-m-d') . ' ' . $time;
$sy = ((int) date('n') >= 6)
    ? date('Y') . '-' . ((int) date('Y') + 1)
    : ((int) date('Y') - 1) . '-' . date('Y');

// ---------------------------------------------------------------------------
// 3. Seed Clubs (Submodule #10 — Club Directory)
// ---------------------------------------------------------------------------
$clubStmt = $cc->prepare(
    'INSERT INTO clubs (club_name, category, description, adviser_id, adviser, adviser_email, contact_phone, status, created_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
);

$clubsSpec = [
    [
        'BCP Computing & Innovation Society',
        'Academic',
        'The official student organization for software engineering, artificial intelligence, cybersecurity, and campus innovation initiatives at Bestlink College of the Philippines.',
        $adv1Id, (string) $adv1['full_name'], (string) $adv1['email'], '0917-842-1001', 'Active', $dt('-90 days', '08:30:00'),
    ],
    [
        'BCP Civic Service & Red Cross Youth',
        'Community Service',
        'Dedicated to community outreach, blood donation drives, disaster preparedness training, and barangay literacy campaigns across Novaliches and Quezon City.',
        $adv2Id, (string) $adv2['full_name'], (string) $adv2['email'], '0917-842-1002', 'Active', $dt('-85 days', '09:00:00'),
    ],
    [
        'BCP Business & Entrepreneurship Council',
        'Business',
        'Empowers student founders and future managers through startup pitch competitions, financial literacy forums, and campus enterprise expos.',
        $adv2Id, (string) $adv2['full_name'], (string) $adv2['email'], '0917-842-1003', 'Active', $dt('-80 days', '10:00:00'),
    ],
    [
        'BCP Performing Arts & Cultural Guild',
        'Arts & Culture',
        'Celebrates Filipino heritage, choral music, contemporary dance, and collegiate theater productions during institutional ceremonies and regional festivals.',
        $adv1Id, (string) $adv1['full_name'], (string) $adv1['email'], '0917-842-1004', 'Active', $dt('-75 days', '10:30:00'),
    ],
    [
        'BCP Varsity Athletics & Wellness Club',
        'Athletics',
        'Promotes sportsmanship, collegiate athletics, intramural tournaments, and student physical wellness programs across all academic departments.',
        $adv3Id, (string) $adv3['full_name'], (string) $adv3['email'], '0917-842-1005', 'Active', $dt('-70 days', '11:00:00'),
    ],
    [
        'BCP Campus Journalism & Media Circle',
        'Leadership',
        'Trains student writers, photojournalists, and campus broadcasters covering institutional milestones, editorial features, and student governance.',
        $adv4Id, (string) $adv4['full_name'], (string) $adv4['email'], '0917-842-1006', 'Pending', $dt('-12 days', '14:00:00'),
    ],
];

$clubIds = [];
foreach ($clubsSpec as $row) {
    $clubStmt->execute($row);
    $clubIds[] = (int) $cc->lastInsertId();
}
[$cTech, $cCivic, $cBiz, $cArts, $cSports, $cMedia] = $clubIds;
echo "[2/10] Seeded 6 accredited BCP clubs.\n";

// ---------------------------------------------------------------------------
// 4. Seed Club Memberships (Submodules #1 & #2)
// ---------------------------------------------------------------------------
$memStmt = $cc->prepare(
    'INSERT INTO club_membership_applications
     (club_id, user_id, student_id, reason_for_joining, areas_of_interest, preferred_participation, agreement, status, active_membership_token, submitted_at, reviewed_at, reviewed_by, rejection_reason)
     VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?)'
);

$memData = [
    // Student 1 (Jhon Reoyan Acoymo)
    [$cTech,   $stu1Id, $stu1Sid, 'I want to collaborate on full-stack web apps, join intercollegiate hackathons, and mentor junior IT students.', 'Web Development, AI Systems, UI/UX Architecture', 'Leadership roles', 'Approved', 'ACTIVE', $dt('-60 days', '09:15:00'), $dt('-59 days', '14:00:00'), $adv1Id, null],
    [$cCivic,  $stu1Id, $stu1Sid, 'Passionate about giving back to our local Novaliches community through literacy drives and campus outreach.', 'Community Outreach, First Aid, Digital Tutoring', 'Volunteer work', 'Approved', 'ACTIVE', $dt('-45 days', '10:20:00'), $dt('-44 days', '15:10:00'), $adv2Id, null],
    [$cBiz,    $stu1Id, $stu1Sid, 'Interested in combining software product engineering with startup business models and pitch presentations.', 'Tech Startups, Product Strategy, Pitch Decks', 'Project team', 'Pending', 'ACTIVE', $dt('-2 days', '13:45:00'), null, null, null],

    // Student 2 (Student User)
    [$cTech,   $stu2Id, $stu2Sid, 'Eager to sharpen programming fundamentals, attend workshops, and help organize technical seminars.', 'Python, Cloud Computing, Data Analytics', 'Event support', 'Approved', 'ACTIVE', $dt('-58 days', '11:00:00'), $dt('-57 days', '16:20:00'), $adv1Id, null],
    [$cArts,   $stu2Id, $stu2Sid, 'Love stage production and cultural performances during BCP institutional celebrations.', 'Stage Production, Acoustic Music, Cultural Dance', 'Leadership roles', 'Approved', 'ACTIVE', $dt('-40 days', '09:30:00'), $dt('-39 days', '11:15:00'), $adv1Id, null],
    [$cSports, $stu2Id, $stu2Sid, 'Looking forward to participating in intramural basketball and campus wellness runs.', 'Basketball, Fitness Training, Sports Logistics', 'Event support', 'Pending', 'ACTIVE', $dt('-3 days', '16:00:00'), null, null, null],

    // Student 3 (alexistejares)
    [$cTech,   $stu3Id, $stu3Sid, 'Want to build real-world capstone-grade projects and help manage club documentation and events.', 'Frontend Design, QA Testing, Project Management', 'Project team', 'Approved', 'ACTIVE', $dt('-55 days', '08:45:00'), $dt('-54 days', '10:30:00'), $adv1Id, null],
    [$cCivic,  $stu3Id, $stu3Sid, 'Committed to civic engagement, youth leadership, and organizing student volunteer operations.', 'Disaster Preparedness, Outreach Coordination', 'Community outreach', 'Approved', 'ACTIVE', $dt('-42 days', '13:10:00'), $dt('-41 days', '14:40:00'), $adv2Id, null],
    [$cArts,   $stu3Id, $stu3Sid, 'Interested in joining the seasonal theater cast for Foundation Week.', 'Stage Acting, Set Design', 'Event support', 'Rejected', null, $dt('-25 days', '15:00:00'), $dt('-23 days', '10:00:00'), $adv1Id, 'Audition slots for this semester are currently full. Please re-apply next recruitment cycle.'],
];

// Deduplicate if fewer than 3 distinct students exist
$seenMem = [];
foreach ($memData as $m) {
    $key = $m[0] . ':' . $m[1] . ':' . $m[6];
    if (isset($seenMem[$key])) {
        continue;
    }
    $seenMem[$key] = true;
    $memStmt->execute($m);
}
echo "[3/10] Seeded student club membership applications (Approved, Pending, Rejected).\n";

// ---------------------------------------------------------------------------
// 5. Seed Elections, Positions, Candidates, Votes & Synced Club Officers (#3)
// ---------------------------------------------------------------------------
$elStmt = $cc->prepare(
    'INSERT INTO club_elections
     (club_id, title, school_year, description, nomination_start_at, nomination_end_at, voting_start_at, voting_end_at, status, finalized_at, finalized_by, created_by)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
);

// Election 1: Finalized (Computing & Innovation Society)
$elStmt->execute([
    $cTech, 'Annual Club Officer Elections', $sy,
    'Official electronic elections for the Executive Board of the BCP Computing & Innovation Society.',
    $dt('-50 days', '08:00:00'), $dt('-43 days', '17:00:00'),
    $dt('-42 days', '08:00:00'), $dt('-40 days', '17:00:00'),
    'Finalized', $dt('-39 days', '10:00:00'), $adv1Id, $adv1Id,
]);
$elTechId = (int) $cc->lastInsertId();

// Election 2: Open (Civic Service & Red Cross Youth — live voting ready!)
$elStmt->execute([
    $cCivic, 'Mid-Year Executive Council Election', $sy,
    'Cast your official ballot for the incoming leaders of the BCP Civic Service & Red Cross Youth.',
    $dt('-10 days', '08:00:00'), $dt('-3 days', '17:00:00'),
    $dt('-1 days', '08:00:00'), $dt('+5 days', '17:00:00'),
    'Open', null, null, $adv2Id,
]);
$elCivicId = (int) $cc->lastInsertId();

// Election 3: Nomination (Performing Arts & Cultural Guild — open for candidacy filing!)
$elStmt->execute([
    $cArts, 'Cultural Guild Executive Board Elections', $sy,
    'Nominations are now open for approved guild members who wish to lead upcoming campus productions.',
    $dt('-2 days', '08:00:00'), $dt('+7 days', '17:00:00'),
    $dt('+8 days', '08:00:00'), $dt('+12 days', '17:00:00'),
    'Nomination', null, null, $adv1Id,
]);
$elArtsId = (int) $cc->lastInsertId();

$posStmt = $cc->prepare('INSERT INTO club_election_positions (election_id, position_name, max_winners, sort_order) VALUES (?, ?, 1, ?)');
$candStmt = $cc->prepare(
    'INSERT INTO club_election_candidates (election_id, position_id, user_id, manifesto, platform, status, reviewed_by, reviewed_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
);
$voteStmt = $cc->prepare('INSERT INTO club_election_votes (election_id, position_id, candidate_id, voter_user_id, voted_at) VALUES (?, ?, ?, ?, ?)');

// Positions & Candidates for Election 1 (Finalized)
$posStmt->execute([$elTechId, 'President', 1]);      $pTechPres = (int) $cc->lastInsertId();
$posStmt->execute([$elTechId, 'Vice President', 2]); $pTechVp   = (int) $cc->lastInsertId();
$posStmt->execute([$elTechId, 'Secretary', 3]);      $pTechSec  = (int) $cc->lastInsertId();

$candStmt->execute([$elTechId, $pTechPres, $stu1Id, 'Expand peer coding bootcamps, intercollegiate hackathon funding, and industry mentorship.', 'Innovation First & Open-Source Labs', 'Approved', $adv1Id, $dt('-43 days', '11:00:00')]);
$cTechPres1 = (int) $cc->lastInsertId();
if ($stu2Id !== $stu1Id) {
    $candStmt->execute([$elTechId, $pTechVp, $stu2Id, 'Strengthen workshop attendance tracking and beginner-friendly study groups for first-year IT students.', 'Accessible Tech Education', 'Approved', $adv1Id, $dt('-43 days', '11:15:00')]);
    $cTechVp1 = (int) $cc->lastInsertId();
}
if ($stu3Id !== $stu1Id && $stu3Id !== $stu2Id) {
    $candStmt->execute([$elTechId, $pTechSec, $stu3Id, 'Maintain transparent activity reports, event documentation, and rapid member communication.', 'Transparent Governance', 'Approved', $adv1Id, $dt('-43 days', '11:30:00')]);
    $cTechSec1 = (int) $cc->lastInsertId();
}

// Votes for Election 1
foreach (array_unique([$stu1Id, $stu2Id, $stu3Id]) as $voterId) {
    $voteStmt->execute([$elTechId, $pTechPres, $cTechPres1, $voterId, $dt('-41 days', '10:30:00')]);
    if (isset($cTechVp1)) {
        $voteStmt->execute([$elTechId, $pTechVp, $cTechVp1, $voterId, $dt('-41 days', '10:30:00')]);
    }
    if (isset($cTechSec1)) {
        $voteStmt->execute([$elTechId, $pTechSec, $cTechSec1, $voterId, $dt('-41 days', '10:30:00')]);
    }
}

// Positions & Candidates for Election 2 (Open Voting)
$posStmt->execute([$elCivicId, 'President', 1]);      $pCivicPres = (int) $cc->lastInsertId();
$posStmt->execute([$elCivicId, 'Vice President', 2]); $pCivicVp   = (int) $cc->lastInsertId();

$candStmt->execute([$elCivicId, $pCivicPres, $stu3Id, 'Organize quarterly barangay outreach drives and expand certified first-aid seminars on campus.', 'Service With Compassion', 'Approved', $adv2Id, $dt('-3 days', '14:00:00')]);
$cCivicPres1 = (int) $cc->lastInsertId();
if ($stu1Id !== $stu3Id) {
    $candStmt->execute([$elCivicId, $pCivicVp, $stu1Id, 'Digitize volunteer hour tracking and partner with computing clubs for community digital literacy.', 'Connected Civic Action', 'Approved', $adv2Id, $dt('-3 days', '14:15:00')]);
}

// Positions for Election 3 (Nomination)
$posStmt->execute([$elArtsId, 'President', 1]);
$posStmt->execute([$elArtsId, 'Vice President', 2]);
$posStmt->execute([$elArtsId, 'Production Manager', 3]);

// Official Synced Club Officers
$offStmt = $cc->prepare('INSERT INTO club_officers (club_id, user_id, officer_name, position, election_id) VALUES (?, ?, ?, ?, ?)');
$offStmt->execute([$cTech,  $stu1Id, (string) $stu1['full_name'], 'President', $elTechId]);
if ($stu2Id !== $stu1Id) {
    $offStmt->execute([$cTech,  $stu2Id, (string) $stu2['full_name'], 'Vice President', $elTechId]);
}
if ($stu3Id !== $stu1Id && $stu3Id !== $stu2Id) {
    $offStmt->execute([$cTech,  $stu3Id, (string) $stu3['full_name'], 'Secretary', $elTechId]);
}
$offStmt->execute([$cCivic, $stu3Id, (string) $stu3['full_name'], 'Vice President', null]);
$offStmt->execute([$cArts,  $stu2Id, (string) $stu2['full_name'], 'President', null]);
$offStmt->execute([$cBiz,   null,    'Patricia Mae Dizon',        'President', null]);
$offStmt->execute([$cSports, null,   'Marco Antonio Reyes',       'Team Captain', null]);
echo "[4/10] Seeded 3 elections (Finalized, Open, Nomination), ballots, and official officers.\n";

// ---------------------------------------------------------------------------
// 6. Seed Announcements & Events
// ---------------------------------------------------------------------------
$annStmt = $cc->prepare(
    'INSERT INTO club_announcements (club_id, title, content, posted_at, is_pinned) VALUES (?, ?, ?, ?, ?)'
);
$annStmt->execute([$cTech,  'BCP Innovation Week & Hackathon Registration Now Open', 'Form your 3-member teams for the upcoming BCP Campus Innovation Hackathon! Mentorship sessions begin next week at the Computer Studies Laboratory.', $dt('-2 days', '09:00:00'), 1]);
$annStmt->execute([$cTech,  'Git, Cloud Deployment & API Security Study Jam', 'Join our weekend peer workshop covering Git workflows, PHP/PDO security best practices, and responsive UI design. Certificates of participation will be issued.', $dt('-6 days', '14:30:00'), 1]);
$annStmt->execute([$cCivic, 'Barangay Kaligayahan Clean-Up & First-Aid Orientation', 'All approved Civic Service members are invited to our Saturday outreach activity. Verified volunteer service hours will be credited upon completion.', $dt('-1 days', '10:00:00'), 1]);
$annStmt->execute([$cBiz,   'Call for Student Startup Pitch Decks — Q2 Demo Day', 'Prepare your 5-minute startup pitch deck for the BCP Young Founders Demo Day. Faculty mentors are available for pitch coaching every Wednesday.', $dt('-4 days', '11:15:00'), 1]);
$annStmt->execute([$cArts,  'Open Auditions & Production Crew Sign-Up for Cultural Night', 'Singers, dancers, musicians, and technical stage crew are welcome to register for the upcoming BCP Cultural Showcase.', $dt('-5 days', '15:00:00'), 1]);

$evStmt = $cc->prepare(
    'INSERT INTO club_events (club_id, title, description, event_type, event_date, start_time, end_time, venue, is_pinned, status, created_by)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
);

// Event 1: Past Published with Finalized Attendance (Tech Summit)
$evStmt->execute([$cTech, 'BCP Annual Tech Summit & Web Dev Bootcamp', 'Full-day hands-on engineering bootcamp covering modern web architecture, database security, and collaborative capstone workflows.', 'Workshop', $d('-18 days'), '09:00:00', '16:00:00', 'MV Building 3rd Floor, Auditorium', 0, 'Published', $adv1Id]);
$ev1 = (int) $cc->lastInsertId();

// Event 2: Past Published with Finalized Attendance (Community Outreach)
$evStmt->execute([$cCivic, 'Barangay Kaligayahan Community Literacy & Outreach', 'Youth volunteers conducted reading sessions, school supply distribution, and basic first-aid awareness for elementary learners.', 'Outreach', $d('-11 days'), '08:00:00', '12:00:00', 'Barangay Kaligayahan Multi-Purpose Hall', 0, 'Published', $adv2Id]);
$ev2 = (int) $cc->lastInsertId();

// Event 3: Published Today (Live Open Attendance!)
$evStmt->execute([$cTech, 'General Assembly & AI Engineering Seminar', 'Mid-semester general assembly featuring guest industry speakers on applied AI tools and ethical software engineering.', 'Seminar', $d('today'), '08:00:00', '21:00:00', 'BCP Main Campus, AVR Room 204', 1, 'Published', $adv1Id]);
$ev3 = (int) $cc->lastInsertId();

// Event 4: Published Upcoming
$evStmt->execute([$cTech, 'Intercollegiate Coding Challenge Qualifiers', 'Timed algorithmic and web application sprint to select BCP representatives for the NCR Intercollegiate Hackathon.', 'Competition', $d('+9 days'), '13:00:00', '17:30:00', 'CCS Innovation Lab 401', 1, 'Published', $adv1Id]);
$ev4 = (int) $cc->lastInsertId();

// Event 5: Published Upcoming (Civic Blood Drive)
$evStmt->execute([$cCivic, 'Campus Blood Donation & Wellness Drive', 'Coordinated blood donation campaign in partnership with Philippine Red Cross Quezon City Chapter.', 'Community Service', $d('+14 days'), '08:30:00', '15:00:00', 'BCP Covered Court', 1, 'Published', $adv2Id]);
$ev5 = (int) $cc->lastInsertId();

// Event 6: Draft (Business Summit)
$evStmt->execute([$cBiz, 'Founders Week Business Pitch & Expo', 'Student entrepreneurs showcase prototypes and business plans to invited alumni investors and faculty panelists.', 'Exhibition', $d('+25 days'), '09:00:00', '16:00:00', 'BCP Main Lobby & Activity Center', 0, 'Draft', $adv2Id]);
$ev6 = (int) $cc->lastInsertId();

// Event 7: Completed (Cultural Night)
$evStmt->execute([$cArts, 'BCP Freshmen Cultural Showcase & Music Night', 'Evening showcase of student choir, contemporary dance, acoustic ensembles, and stage theater productions.', 'Cultural', $d('-28 days'), '17:00:00', '20:30:00', 'BCP Covered Court & Main Stage', 0, 'Completed', $adv1Id]);
$ev7 = (int) $cc->lastInsertId();
echo "[5/10] Seeded 5 announcements and 7 events (Published, Completed, Draft).\n";

// ---------------------------------------------------------------------------
// 7. Seed Event Participants & Attendance Sessions (Submodule #5)
// ---------------------------------------------------------------------------
$partStmt = $cc->prepare(
    'INSERT INTO club_event_participants (event_id, club_id, user_id, status, registered_at, reviewed_at, reviewed_by)
     VALUES (?, ?, ?, ?, ?, ?, ?)'
);

$pIds = [];
$addPart = static function (int $evId, int $cId, int $uId, string $st, string $regAt, ?string $revAt, ?int $revBy) use ($partStmt, &$pIds): int {
    $partStmt->execute([$evId, $cId, $uId, $st, $regAt, $revAt, $revBy]);
    $id = (int) $GLOBALS['cc']->lastInsertId();
    $pIds["{$evId}:{$uId}"] = $id;
    return $id;
};

// Event 1 participants (all 3 approved)
foreach (array_unique([$stu1Id, $stu2Id, $stu3Id]) as $sid) {
    $addPart($ev1, $cTech, $sid, 'Approved', $dt('-22 days', '10:00:00'), $dt('-21 days', '14:00:00'), $adv1Id);
}
// Event 2 participants (stu1, stu3 approved)
foreach (array_unique([$stu1Id, $stu3Id]) as $sid) {
    $addPart($ev2, $cCivic, $sid, 'Approved', $dt('-15 days', '09:30:00'), $dt('-14 days', '11:00:00'), $adv2Id);
}
// Event 3 participants (all 3 approved — live open attendance!)
foreach (array_unique([$stu1Id, $stu2Id, $stu3Id]) as $sid) {
    $addPart($ev3, $cTech, $sid, 'Approved', $dt('-3 days', '09:00:00'), $dt('-2 days', '13:00:00'), $adv1Id);
}
// Event 4 participants (stu1 approved, stu2 pending screening)
$addPart($ev4, $cTech, $stu1Id, 'Approved', $dt('-1 days', '11:00:00'), $dt('-1 days', '15:00:00'), $adv1Id);
if ($stu2Id !== $stu1Id) {
    $addPart($ev4, $cTech, $stu2Id, 'Pending', $dt('today', '08:30:00'), null, null);
}

$attStmt = $cc->prepare(
    'INSERT INTO club_event_attendance
     (event_id, opened_at, closed_at, status, location, session_date, session_start_time, session_end_time, attendance_open_at, attendance_deadline, attendance_method, access_token, attendance_code, finalized_at, created_by)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
);
$attRecStmt = $cc->prepare(
    'INSERT INTO club_event_attendance_records
     (attendance_id, event_id, participant_id, user_id, attendance_status, marked_at, marked_by)
     VALUES (?, ?, ?, ?, ?, ?, ?)'
);

// Session 1: Finalized (Event 1)
$attStmt->execute([
    $ev1, $dt('-18 days', '09:00:00'), $dt('-18 days', '16:15:00'), 'Closed',
    'MV Building 3rd Floor, Auditorium', $d('-18 days'), '09:00:00', '16:00:00',
    $dt('-18 days', '09:00:00'), $dt('-18 days', '16:00:00'), 'Attendance Code',
    bin2hex(random_bytes(16)), 'TECH2026', $dt('-18 days', '16:30:00'), $adv1Id,
]);
$att1 = (int) $cc->lastInsertId();
foreach (array_unique([$stu1Id, $stu2Id, $stu3Id]) as $sid) {
    $attRecStmt->execute([$att1, $ev1, $pIds["{$ev1}:{$sid}"], $sid, 'Present', $dt('-18 days', '09:20:00'), $sid]);
}

// Session 2: Finalized (Event 2)
$attStmt->execute([
    $ev2, $dt('-11 days', '08:00:00'), $dt('-11 days', '12:10:00'), 'Closed',
    'Barangay Kaligayahan Multi-Purpose Hall', $d('-11 days'), '08:00:00', '12:00:00',
    $dt('-11 days', '08:00:00'), $dt('-11 days', '12:00:00'), 'Attendance Code',
    bin2hex(random_bytes(16)), 'CIVIC2026', $dt('-11 days', '12:30:00'), $adv2Id,
]);
$att2 = (int) $cc->lastInsertId();
foreach (array_unique([$stu1Id, $stu3Id]) as $sid) {
    $attRecStmt->execute([$att2, $ev2, $pIds["{$ev2}:{$sid}"], $sid, 'Present', $dt('-11 days', '08:15:00'), $sid]);
}

// Session 3: Open Live Session Today (Event 3)
$attStmt->execute([
    $ev3, $dt('today', '08:00:00'), null, 'Open',
    'BCP Main Campus, AVR Room 204', $d('today'), '08:00:00', '21:00:00',
    $dt('today', '08:00:00'), $dt('+1 days', '23:59:00'), 'Attendance Code',
    bin2hex(random_bytes(16)), 'AISEM26', null, $adv1Id,
]);
$att3 = (int) $cc->lastInsertId();
foreach (array_unique([$stu1Id, $stu2Id, $stu3Id]) as $sid) {
    $stVal = ($sid === $stu2Id && $stu2Id !== $stu1Id) ? 'Present' : 'Not Marked';
    $attRecStmt->execute([$att3, $ev3, $pIds["{$ev3}:{$sid}"], $sid, $stVal, $stVal === 'Present' ? $dt('today', '09:05:00') : null, $stVal === 'Present' ? $sid : null]);
}
echo "[6/10] Seeded attendance sessions (2 Finalized + 1 Open live session).\n";

// ---------------------------------------------------------------------------
// 8. Seed Club Achievement Records (Submodule #6)
// ---------------------------------------------------------------------------
$achStmt = $cc->prepare(
    'INSERT INTO club_achievements
     (club_id, event_id, title, level, category, award_rank, achieved_date, issuing_body, description, status, verified_by, verified_at, verification_remarks, created_by)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
);
$achRecStmt = $cc->prepare('INSERT INTO club_achievement_recipients (achievement_id, user_id, role_note) VALUES (?, ?, ?)');

$achStmt->execute([
    $cTech, $ev1, 'NCR Intercollegiate Software Innovation Hackathon', 'Regional', 'Competition', 'Champion (1st Place)',
    $d('-16 days'), 'Commission on Higher Education — NCR IT Consortium',
    'Built an accessible campus student services web portal prototype that won Best Technical Implementation and Overall Champion.',
    'Verified', $acadId, $dt('-14 days', '11:00:00'), 'Verified against official CHED NCR certificate of award.', $adv1Id,
]);
$ach1 = (int) $cc->lastInsertId();
$achRecStmt->execute([$ach1, $stu1Id, 'Team Lead']);
if ($stu2Id !== $stu1Id) {
    $achRecStmt->execute([$ach1, $stu2Id, 'Backend Developer']);
}

$achStmt->execute([
    $cTech, null, 'Philippine National Collegiate Web & AI Summit', 'National', 'Academic', '2nd Runner-Up',
    $d('-30 days'), 'Philippine Society of IT Educators (PSITE)',
    'Recognized among 48 university entries nationwide for applied AI drafting and institutional analytics.',
    'Verified', $osaId, $dt('-28 days', '15:30:00'), 'Certified true copy of plaque and roster verified.', $adv1Id,
]);
$ach2 = (int) $cc->lastInsertId();
$achRecStmt->execute([$ach2, $stu1Id, 'Lead Presenter']);
if ($stu3Id !== $stu1Id && $stu3Id !== $stu2Id) {
    $achRecStmt->execute([$ach2, $stu3Id, 'UI/UX Designer']);
}

$achStmt->execute([
    $cCivic, $ev2, 'Quezon City Youth Civic Leadership Citation', 'District', 'Community Service', 'Outstanding Youth Organization',
    $d('-9 days'), 'Quezon City Youth Development Office',
    'Honored for sustained barangay literacy tutoring and emergency preparedness workshops in District 5.',
    'Verified', $osaId, $dt('-7 days', '10:15:00'), 'Verified with official Barangay Kaligayahan commendation letter.', $adv2Id,
]);
$ach3 = (int) $cc->lastInsertId();
$achRecStmt->execute([$ach3, $stu1Id, 'Volunteer Coordinator']);
if ($stu3Id !== $stu1Id) {
    $achRecStmt->execute([$ach3, $stu3Id, 'Operations Lead']);
}

$achStmt->execute([
    $cArts, null, 'BCP Institutional Cultural Arts Showcase', 'School', 'Arts & Culture', 'Best Ensemble Performance',
    $d('-5 days'), 'Bestlink College of the Philippines — Student Affairs',
    'Awarded for an original contemporary Filipino dance and choral production during the campus cultural festival.',
    'Pending', null, null, null, $adv1Id,
]);
$ach4 = (int) $cc->lastInsertId();
$achRecStmt->execute([$ach4, $stu2Id, 'Lead Performer']);
echo "[7/10] Seeded 4 club achievements (3 Verified + 1 Pending review) with credited student recipients.\n";

// ---------------------------------------------------------------------------
// 9. Seed Budget Requests & Itemized Line Items (Submodule #7)
// ---------------------------------------------------------------------------
$brStmt = $cc->prepare(
    'INSERT INTO club_budget_requests
     (club_id, event_id, title, purpose, requested_amount, approved_amount, actual_spent, needed_date, status, submitted_by, adviser_reviewed_by, adviser_reviewed_at, osa_reviewed_by, osa_reviewed_at, liquidated_by, liquidated_at, remarks)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
);
$biStmt = $cc->prepare('INSERT INTO club_budget_items (budget_request_id, item_name, quantity, unit_cost, subtotal) VALUES (?, ?, ?, ?, ?)');

// Budget 1: Liquidated
$brStmt->execute([
    $cTech, $ev1, 'Annual Tech Summit & Web Dev Bootcamp Budget',
    'Workshop kits, printed certificates, speaker tokens, and refreshment packs for student attendees and guest speakers.',
    18500.00, 18000.00, 17450.00, $d('-20 days'), 'Liquidated',
    $adv1Id, $adv1Id, $dt('-26 days', '10:00:00'), $osaId, $dt('-24 days', '14:00:00'),
    $adv1Id, $dt('-15 days', '16:00:00'), 'All official receipts verified; ₱550.00 unspent balance returned to Student Affairs.',
]);
$br1 = (int) $cc->lastInsertId();
$biStmt->execute([$br1, 'Participant Kits & Printed Certificates', 60, 125.00, 7500.00]);
$biStmt->execute([$br1, 'Guest Speaker Tokens & Plaques', 4, 1500.00, 6000.00]);
$biStmt->execute([$br1, 'Refreshments & Drinking Water', 50, 100.00, 5000.00]);

// Budget 2: OSA_Approved (Ready for Liquidation)
$brStmt->execute([
    $cCivic, $ev5, 'Campus Blood Donation & Wellness Drive Supplies',
    'Medical first-aid kits, donor recovery snacks, registration tarpaulins, and volunteer ID lanyards.',
    12000.00, 12000.00, null, $d('+10 days'), 'OSA_Approved',
    $adv2Id, $adv2Id, $dt('-6 days', '09:30:00'), $osaId, $dt('-4 days', '13:15:00'),
    null, null, 'Approved in full. Submit liquidation receipts within 7 days after the event.',
]);
$br2 = (int) $cc->lastInsertId();
$biStmt->execute([$br2, 'Donor Recovery Meals & Juice Packs', 80, 95.00, 7600.00]);
$biStmt->execute([$br2, 'First-Aid Kits & Sanitizing Supplies', 4, 750.00, 3000.00]);
$biStmt->execute([$br2, 'Event Tarpaulins & Directional Signage', 2, 700.00, 1400.00]);

// Budget 3: Adviser_Approved (Pending Administrator Approval!)
$brStmt->execute([
    $cBiz, $ev6, 'Founders Week Business Pitch & Expo Booths',
    'Modular booth panels, judging scoreboards, printed programs, and awards for top 3 student startup pitches.',
    15200.00, null, null, $d('+20 days'), 'Adviser_Approved',
    $adv2Id, $adv2Id, $dt('-2 days', '15:00:00'), null, null,
    null, null, 'Endorsed by Faculty Adviser for Administrator funding review.',
]);
$br3 = (int) $cc->lastInsertId();
$biStmt->execute([$br3, 'Exhibit Booth Backdrop & Table Linens', 8, 950.00, 7600.00]);
$biStmt->execute([$br3, 'Startup Pitch Cash Prizes & Trophies', 3, 2000.00, 6000.00]);
$biStmt->execute([$br3, 'Printed Judging Rubrics & Event Programs', 80, 20.00, 1600.00]);

// Budget 4: Draft
$brStmt->execute([
    $cArts, null, 'Cultural Night Lighting & Costume Refurbishment',
    'Stage lighting rental and traditional Filipino folk dance costume cleaning and repair.',
    9800.00, null, null, $d('+30 days'), 'Draft',
    $adv1Id, null, null, null, null,
    null, null, 'Draft proposal under preparation with student officers.',
]);
$br4 = (int) $cc->lastInsertId();
$biStmt->execute([$br4, 'LED Stage Lighting Package Rental', 1, 5800.00, 5800.00]);
$biStmt->execute([$br4, 'Traditional Costume Cleaning & Tailoring', 16, 250.00, 4000.00]);
echo "[8/10] Seeded 4 itemized budget proposals (Liquidated, Approved, Pending, Draft).\n";

// ---------------------------------------------------------------------------
// 10. Seed Inter-club Communication (Submodule #8) & Volunteer Tracking (#9)
// ---------------------------------------------------------------------------
$thStmt = $cc->prepare(
    'INSERT INTO interclub_threads (subject, sender_club_id, sender_user_id, thread_type, is_broadcast, status, created_at, updated_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
);
$recStmt = $cc->prepare('INSERT INTO interclub_recipients (thread_id, target_club_id, is_read, read_at) VALUES (?, ?, ?, ?)');
$msgStmt = $cc->prepare('INSERT INTO interclub_messages (thread_id, sender_club_id, sender_user_id, message, sent_at) VALUES (?, ?, ?, ?, ?)');

// Thread 1: Official Admin Campus Broadcast
$thStmt->execute([
    'Official Campus Advisory: Foundation Week Co-Curricular Booth Guidelines', null, $osaId,
    'Official Notice', 1, 'Open', $dt('-5 days', '09:00:00'), $dt('-5 days', '09:00:00'),
]);
$th1 = (int) $cc->lastInsertId();
foreach ([$cTech, $cCivic, $cBiz, $cArts, $cSports] as $tcId) {
    $isRd = in_array($tcId, [$cTech, $cCivic], true) ? 1 : 0;
    $recStmt->execute([$th1, $tcId, $isRd, $isRd ? $dt('-4 days', '11:00:00') : null]);
}
$msgStmt->execute([$th1, null, $osaId, "Dear Club Advisers and Officers,\n\nPlease finalize your organization booth plans and budget proposals at least 14 days before Foundation Week. All approved clubs must submit post-event activity reports and attendance logs through SMS 2.\n\nThank you,\nCo-Curricular Administration", $dt('-5 days', '09:00:00')]);

// Thread 2: Joint Event Collaboration (Computing Society <-> Civic Service)
$thStmt->execute([
    'Joint Proposal: Tech for Good Community Digital Literacy Camp', $cTech, $adv1Id,
    'Joint Event', 0, 'Open', $dt('-3 days', '10:30:00'), $dt('-1 days', '14:20:00'),
]);
$th2 = (int) $cc->lastInsertId();
$recStmt->execute([$th2, $cCivic, 1, $dt('-2 days', '09:10:00')]);
$msgStmt->execute([$th2, $cTech, $adv1Id, 'Good day Dr. Santos! Our Computing & Innovation Society officers would like to co-host a Saturday Digital Literacy Camp with Civic Service & Red Cross Youth for Barangay Kaligayahan senior high students.', $dt('-3 days', '10:30:00')]);
$msgStmt->execute([$th2, $cCivic, $adv2Id, 'Wonderful initiative Dr. Cruz! We can coordinate the barangay venue, student volunteer sign-ups, and service hour credits. Let us meet Thursday at 2:00 PM to finalize the schedule.', $dt('-2 days', '09:20:00')]);
$msgStmt->execute([$th2, $cTech, $adv1Id, 'Confirmed for Thursday at 2:00 PM! We will bring the draft module syllabus and laptop loan checklist.', $dt('-1 days', '14:20:00')]);

// Thread 3: Collaboration (Business Council -> Performing Arts)
$thStmt->execute([
    'Audio-Visual & Stage Emcee Collaboration for Founders Demo Day', $cBiz, $adv2Id,
    'Collaboration', 0, 'Open', $dt('-2 days', '15:40:00'), $dt('-2 days', '15:40:00'),
]);
$th3 = (int) $cc->lastInsertId();
$recStmt->execute([$th3, $cArts, 0, null]);
$msgStmt->execute([$th3, $cBiz, $adv2Id, 'Hello Cultural Guild team! Would two of your student hosts and audio technicians be available to support our upcoming Founders Week Business Pitch & Expo?', $dt('-2 days', '15:40:00')]);

// Volunteer Opportunities & Logs (Submodule #9)
$oppStmt = $cc->prepare(
    'INSERT INTO volunteer_opportunities (club_id, event_id, title, description, service_date, location, max_hours, status, created_by)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
);
$oppStmt->execute([$cCivic, $ev2, 'Barangay Kaligayahan Literacy & Outreach Drive', 'Assist in reading workshops, kit packing, and attendance registration for elementary learners.', $d('-11 days'), 'Barangay Kaligayahan Multi-Purpose Hall', 4.00, 'Open', $adv2Id]);
$opp1 = (int) $cc->lastInsertId();

$oppStmt->execute([$cTech, $ev1, 'Digital Literacy & Peer Coding Mentorship', 'Guide junior students through HTML/CSS basics, Git setup, and safe digital citizenship.', $d('+6 days'), 'CCS Computer Laboratory 302', 3.00, 'Open', $adv1Id]);
$opp2 = (int) $cc->lastInsertId();

$oppStmt->execute([$cCivic, $ev5, 'Campus Blood Donation Logistics & Donor Care', 'Manage donor sign-in desks, distribute recovery snacks, and assist Philippine Red Cross nurses.', $d('+14 days'), 'BCP Covered Court', 4.00, 'Open', $adv2Id]);
$opp3 = (int) $cc->lastInsertId();

$vLogStmt = $cc->prepare(
    'INSERT INTO volunteer_hour_logs
     (opportunity_id, club_id, user_id, activity_title, service_date, hours_logged, proof_notes, status, verified_by, verified_at, remarks)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
);

$vLogStmt->execute([$opp1, $cCivic, $stu1Id, 'Barangay Kaligayahan Literacy & Outreach Drive', $d('-11 days'), 4.0, 'Facilitated Grade 5 reading group and assisted with school supply distribution.', 'Verified', $adv2Id, $dt('-10 days', '10:00:00'), 'Confirmed via attendance roster and outreach photos.']);
$vLogStmt->execute([$opp2, $cTech,  $stu1Id, 'Peer Web Development Mentorship Session', $d('-18 days'), 3.0, 'Mentored 12 freshmen during the Annual Tech Summit hands-on HTML/CSS lab.', 'Verified', $adv1Id, $dt('-17 days', '15:20:00'), 'Verified by Faculty Adviser.']);
$vLogStmt->execute([$opp3, $cCivic, $stu1Id, 'Pre-Event Blood Drive Registration Desk Setup', $d('-1 days'), 2.5, 'Prepared donor pre-screening forms and directional signage at the Covered Court.', 'Pending', null, null, null]);

if ($stu2Id !== $stu1Id) {
    $vLogStmt->execute([$opp2, $cTech, $stu2Id, 'Annual Tech Summit Technical AV & Lab Support', $d('-18 days'), 4.0, 'Configured projector setup, Wi-Fi troubleshooting, and participant check-in.', 'Verified', $adv1Id, $dt('-17 days', '15:30:00'), 'Verified by Faculty Adviser.']);
}
if ($stu3Id !== $stu1Id && $stu3Id !== $stu2Id) {
    $vLogStmt->execute([$opp1, $cCivic, $stu3Id, 'Barangay Kaligayahan Literacy & Outreach Drive', $d('-11 days'), 3.5, 'Managed volunteer sign-in sheets and parent coordination desk.', 'Verified', $adv2Id, $dt('-10 days', '10:15:00'), 'Verified by Faculty Adviser.']);
    $vLogStmt->execute([$opp3, $cCivic, $stu3Id, 'Outreach Supply Inventory & First-Aid Packing', $d('-2 days'), 2.0, 'Assembled 20 emergency first-aid pouches for upcoming drive.', 'Pending', null, null, null]);
}
echo "[9/10] Seeded 3 inter-club threads, 3 volunteer drives, and volunteer hour logs.\n";

// ---------------------------------------------------------------------------
// 11. Seed Event & Activity Logs (Submodule #4) & In-App Notifications
// ---------------------------------------------------------------------------
$logStmt = $cc->prepare(
    'INSERT INTO club_activity_logs
     (club_id, event_id, actor_user_id, action_type, title, summary, remarks, turnout_present, turnout_total, logged_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
);

$actLogs = [
    [$cTech,  $ev1, $adv1Id, 'post_event_report',    'Post-Event Report: BCP Annual Tech Summit & Web Dev Bootcamp', 'Successfully conducted a full-day technical bootcamp with 100% approved participant turnout. Students completed deployable web prototypes.', 'Recommended for next semester expansion.', count(array_unique([$stu1Id, $stu2Id, $stu3Id])), count(array_unique([$stu1Id, $stu2Id, $stu3Id])), $dt('-17 days', '17:00:00')],
    [$cCivic, $ev2, $adv2Id, 'post_event_report',    'Post-Event Report: Barangay Kaligayahan Community Literacy & Outreach', 'Delivered literacy tutorials and distributed 75 school kits in partnership with Barangay Kaligayahan officials.', 'Commendation letter received from Barangay Council.', count(array_unique([$stu1Id, $stu3Id])), count(array_unique([$stu1Id, $stu3Id])), $dt('-10 days', '14:30:00')],
    [$cTech,  null, $adv1Id, 'election_finalized',   'Finalized Annual Club Officer Elections (' . $sy . ')', 'Certified official election results and automatically synchronized President, Vice President, and Secretary into the club officers roster.', null, null, null, $dt('-39 days', '10:05:00')],
    [$cTech,  $ev1, $acadId, 'achievement_verified', 'Verified Regional Award: NCR Intercollegiate Software Innovation Hackathon', 'Officially verified Champion (1st Place) regional distinction and credited participating student members.', null, null, null, $dt('-14 days', '11:05:00')],
    [$cCivic, $ev5, $osaId,  'budget_approved',      'Approved Budget Proposal: Campus Blood Donation & Wellness Drive Supplies', 'Administrator approved ₱12,000.00 funding allocation for donor recovery packs and medical supplies.', null, null, null, $dt('-4 days', '13:20:00')],
    [$cTech,  $ev3, $adv1Id, 'event_published',      'Published Event: General Assembly & AI Engineering Seminar', 'Published club seminar and opened participant registration and live attendance tracking.', null, null, null, $dt('-3 days', '08:30:00')],
    [$cCivic, null, $adv2Id, 'volunteer_verified',   'Verified Student Volunteer Hours — Barangay Outreach', 'Verified student civic service hours logged from Barangay Kaligayahan Literacy & Outreach Drive.', null, null, null, $dt('-10 days', '10:20:00')],
    [$cBiz,   null, $adv2Id, 'manual_activity_log',  'General Assembly & Q2 Startup Planning Meeting', 'Officers convened to finalize judging rubrics, mentor invitations, and exhibit layout for Founders Week Demo Day.', 'Next check-in scheduled next Wednesday.', 18, 20, $dt('-2 days', '16:15:00')],
];
foreach ($actLogs as $al) {
    $logStmt->execute($al);
}

$notifStmt = $cc->prepare(
    'INSERT INTO cocurricular_notifications (user_id, title, message, type, related_id, related_module, destination_url, is_read, created_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
);
$notifs = [
    [$stu1Id, 'Election Voting Open', 'Voting is now open for Mid-Year Executive Council Election (BCP Civic Service & Red Cross Youth).', 'election_open', $elCivicId, 'cocurricular', '/modules/cocurricular/pages/club-officer-elections.php?election_id=' . $elCivicId, 0, $dt('-1 days', '08:05:00')],
    [$stu1Id, 'Attendance Open Now', 'Live attendance check-in is open for General Assembly & AI Engineering Seminar.', 'attendance_open', $att3, 'cocurricular', '/modules/cocurricular/pages/my-club.php?club_id=' . $cTech . '#attendance', 0, $dt('today', '08:05:00')],
    [$stu1Id, 'Achievement Officially Verified', 'Your award "NCR Intercollegiate Software Innovation Hackathon" has been verified and added to your Co-Curricular Portfolio.', 'achievement_verified', $ach1, 'cocurricular', '/modules/cocurricular/pages/club-achievement-records.php', 1, $dt('-14 days', '11:10:00')],
    [$adv1Id, 'New Inter-club Reply', 'Dr. Roberto M. Santos replied to "Joint Proposal: Tech for Good Community Digital Literacy Camp".', 'interclub_message', $th2, 'cocurricular', '/modules/cocurricular/pages/inter-school-communication.php?thread_id=' . $th2, 0, $dt('-2 days', '09:25:00')],
    [$osaId,  'Budget Proposal Awaiting Approval', 'BCP Business & Entrepreneurship Council submitted "Founders Week Business Pitch & Expo Booths" (₱15,200.00) for approval.', 'budget_submitted', $br3, 'cocurricular', '/modules/cocurricular/pages/budget-requests.php?status=Adviser_Approved', 0, $dt('-2 days', '15:05:00')],
    [$acadId, 'Achievement Pending Co-Verification', 'BCP Performing Arts & Cultural Guild submitted "BCP Institutional Cultural Arts Showcase" for verification.', 'achievement_submitted', $ach4, 'cocurricular', '/modules/cocurricular/pages/club-achievement-records.php?status=Pending', 0, $dt('-5 days', '16:00:00')],
];
foreach ($notifs as $nf) {
    $notifStmt->execute($nf);
}
echo "[10/10] Seeded 8 activity logs and 6 role-targeted notifications.\n\n";

echo "=== FINAL COCURRICULAR_DB RECORD COUNTS ===\n";
foreach ($tablesToClear as $tbl) {
    $cnt = (int) $cc->query("SELECT COUNT(*) FROM `{$tbl}`")->fetchColumn();
    printf("  %-34s : %d\n", $tbl, $cnt);
}
echo "\nDone! Fresh Co-Curricular example data is ready across all 10 submodules.\n";
