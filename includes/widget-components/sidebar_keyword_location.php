<?php
return ['render'=>static function(PDO $pdo):string {global $config;return '<h2>Find Members</h2><form method="get" action="'.e($config['base_url'].'/public/search.php').'"><label>What do you need:<input name="q" placeholder="Name or Keyword"></label><label>Search by location:<input name="location" placeholder="City or Post Code"></label><button>Search Now</button></form>';}];
