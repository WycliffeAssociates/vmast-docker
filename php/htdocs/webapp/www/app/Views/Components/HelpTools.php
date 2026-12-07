<?php

// Each function is declared only once, so a process that renders more than one page
// (the HTTP tests) can include this file again.

if (!function_exists('renderTq')) {
    function renderTq($language) {
        if ($language) {
            echo '<button class="btn btn-primary ttools" data-tool="tq">'.__("show_questions").'</button>';
        }
    }
}

if (!function_exists('renderTw')) {
    function renderTw($language) {
        if ($language) {
            echo '<button class="btn btn-primary ttools" data-tool="tw">'.__("show_keywords").'</button>';
        }
    }
}

if (!function_exists('renderTn')) {
    function renderTn($language) {
        if ($language) {
            echo '<button class="btn btn-primary ttools" data-tool="tn">'.__("show_notes").'</button>';
        }
    }
}

if (!function_exists('renderBc')) {
    function renderBc($language) {
        if ($language) {
            echo '<button class="btn btn-primary ttools" data-tool="bc">'.__("show_bible_commentaries").'</button>';
        }
    }
}

if (!function_exists('renderRubric')) {
    function renderRubric($targetLanguage = null, $force = true) {
        if (($targetLanguage && !str_contains($targetLanguage, "sgn")) || $force) {
            echo '<button class="btn btn-primary ttools" data-tool="rubric">'.__("show_rubric").'</button>';
        }
    }
}

if (!function_exists('renderSailDict')) {
    function renderSailDict($targetLanguage = null, $force = true) {
        if (($targetLanguage && str_contains($targetLanguage, "sgn")) || $force) {
            echo '<button class="btn btn-warning ttools" data-tool="saildict">'.__("show_dictionary").'</button>';
        }
    }
}

if (!function_exists('renderSunBible')) {
    function renderSunBible() {
        echo '<button class="btn btn-primary ttools" data-tool="sunbible">'.__("go_sun_bible").'</button>';
    }
}
