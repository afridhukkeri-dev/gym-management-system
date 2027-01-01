<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';

initializeSession();

header('Content-Type: application/javascript; charset=UTF-8');
header('Cache-Control: no-store');

$themePreference = themePreference();
?>
(function () {
    'use strict';

    let preference = <?php echo json_encode($themePreference, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

    function resolvedTheme() {
        return preference;
    }

    function applyTheme() {
        const theme = resolvedTheme();
        document.documentElement.dataset.theme = theme;
        document.documentElement.style.colorScheme = theme;
    }

    function setPreference(nextPreference) {
        preference = ['light', 'dark'].includes(nextPreference)
            ? nextPreference
            : 'light';
        applyTheme();
    }

    applyTheme();

    window.GymTheme = {
        apply: setPreference,
        getPreference: function () {
            return preference;
        },
        getResolvedTheme: resolvedTheme
    };
})();
