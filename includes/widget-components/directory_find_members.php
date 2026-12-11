<?php
require_once __DIR__.'/../directory_search.php';
return ['render' => static function (PDO $pdo): string {
    global $config;
    return '<form class="public-dynamic-form" method="get" action="'.e($config['base_url'].'/public/search.php').'">'
        .'<div class="public-form-field"><label>What do you need:</label><input name="q" placeholder="Name or Keyword" value="'.e(directoryText($_GET,'q')).'"></div>'
        .'<div class="public-form-field"><label>Search by location:</label><input name="location" placeholder="City or Post Code" value="'.e(directoryText($_GET,'location')).'"></div>'
        .'<label class="directory-category-field">Category'.directoryCategorySelect($pdo,$_GET).'</label>'
        .'<button class="public-form-submit" type="submit">Search Now</button></form>';
}];
