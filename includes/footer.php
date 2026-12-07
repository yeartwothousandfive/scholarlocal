<?php
$extraScripts = $extraScripts ?? '';
?>
    <footer>
        <div class="content-wrap footer-inner">
            <div>
                <strong>ScholarLocal</strong>
                <span>PUP Institute of Technology Research Repository</span>
            </div>
            <p>&copy; <?= date('Y') ?> Polytechnic University of the Philippines &middot; The Country's 1st PolytechnicU</p>
        </div>
    </footer>
</div>
<?= $extraScripts ?>
<script src="<?= e(url('assets/js/app.js?v=' . APP_VERSION)) ?>" defer></script>
</body>
</html>