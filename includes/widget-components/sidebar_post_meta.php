<?php
return ['render'=>static function(PDO $pdo):string { $article=$GLOBALS['article']??null;return !empty($article['post_date'])?'<p>Published: '.e($article['post_date']).'</p>':'';}];
