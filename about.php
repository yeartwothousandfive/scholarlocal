<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

$pageTitle = 'About · ' . APP_NAME;
$pageDescription = 'Learn about ScholarLocal, the PUP Institute of Technology research repository built in alignment with ISO/IEC 25010:2023 and RA 10173.';
$activeNav = 'about';
require __DIR__ . '/includes/header.php';
?>
<main class="about-main" id="main-content">
    <div class="content-wrap about-layout">
        <div>
            <p class="eyebrow maroon">ABOUT THE REPOSITORY</p>
            <h1>
                Preserving innovation.<br>
                Advancing technology.
            </h1>
        </div>
        <div class="about-copy">
            <p>
                ScholarLocal is the research repository of the PUP Institute of Technology. It makes
                applied studies, technical projects, and innovations from its eight diploma programs
                more visible, discoverable, and useful to students, faculty, and communities.
            </p>
            <p>
                Powered by full-document TF-IDF vectorization, Cosine Similarity ranking, and Role-Based Access
                Control (RBAC) managed by PUP ITECH Librarians and Super Administrators, the platform supports
                responsible digital preservation and strengthens accessible technical education.
            </p>
            <p>
                Engineered in alignment with <strong>ISO/IEC 25010:2023</strong> software product quality
                standards (Functional Suitability, Performance Efficiency, Compatibility, Interaction Capability,
                Reliability, Security, Maintainability, Flexibility, and Safety) and the Philippine Data Privacy
                Act of 2012 (Republic Act No. 10173).
            </p>
        </div>
    </div>
</main>
<?php require __DIR__ . '/includes/footer.php'; ?>