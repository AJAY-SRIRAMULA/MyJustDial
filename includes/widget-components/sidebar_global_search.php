<?php
return ['render'=>static function(PDO $pdo):string {global $config;return '<h2>Search Website</h2><form method="get" action="'.e($config['base_url'].'/public/search.php').'"><input name="q" placeholder="Search by Keyword"><button>Search Now</button></form>';}];
