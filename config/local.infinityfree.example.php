<?php
/**
 * SMS 2 - InfinityFree Production Configuration Template
 * Upload as config/local.php on server (htdocs/config/local.php)
 * Retrieve values from: InfinityFree Client Area (Account if0_43012814) or vPanel -> MySQL Databases
 */

// Deployment token for /setup/deploy-db.php migration runner. Remove or change after deploy.
define('SMS2_DEPLOY_TOKEN', 'bcp-sms2-deploy-2026');

// Auto-detected when blank, or set explicitly if your domain has a subfolder
// define('BASE_URL', '');

// Database settings from InfinityFree Account / MySQL Databases
define('DB_HOST', 'sql303.infinityfree.com'); // MySQL Hostname for if0_43012814
define('DB_PORT', '3306');
define('DB_NAME', 'if0_43012814_sms2cocurricular'); // Created database name
define('DB_USER', 'if0_43012814');             // Your InfinityFree account username
define('DB_PASS', 'your_hosting_password');    // Your InfinityFree account password
define('DB_CHARSET', 'utf8mb4');

// Single database mapping for Free Plan
define('COCURRICULAR_DB_NAME', 'if0_43012814_sms2cocurricular');
define('CRAD_DB_NAME', 'if0_43012814_sms2cocurricular');
define('STUDENT_PORTAL_DB_NAME', 'if0_43012814_sms2cocurricular');
define('REPORTS_DB_NAME', 'if0_43012814_sms2cocurricular');
define('USERMGMT_DB_NAME', 'if0_43012814_sms2cocurricular');

// Server-Side AI API Keys (Never exposed to browser / clients)
// If set, enables server-side Gemini or OpenAI generation. If not set, system uses local fallback synthesizer.
// define('GEMINI_API_KEY', 'your_gemini_api_key_here');
// define('COCURRICULAR_GEMINI_MODEL', 'gemini-2.5-flash');
// define('OPENAI_API_KEY', 'your_openai_api_key_here');
// define('COCURRICULAR_OPENAI_MODEL', 'gpt-4.1');
