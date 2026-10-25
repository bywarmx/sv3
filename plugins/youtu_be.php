<?php
if (preg_match('#^https?://(www\.)?youtu\.be/[A-Za-z0-9_-]+#i', $url)) {
	$parts = parse_url(trim($url));
	$video_id = '';
	if (!empty($parts['path'])) {
		$video_id = preg_replace('/[^A-Za-z0-9_-].*$/', '', trim($parts['path'], '/'));
	}
	if ($video_id == '') {
		$report = $this->report($url, 'Invalid YouTube URL');
		return;
	}

	$extra_query = '';
	if (!empty($parts['query'])) {
		parse_str($parts['query'], $q);
		if (!empty($q['byw_itag'])) {
			$extra_query = '&byw_itag=' . rawurlencode($q['byw_itag']);
		}
	}

	$url = 'https://www.youtube.com/watch?v=' . rawurlencode($video_id) . $extra_query;
	include(__DIR__ . '/youtube_com.php');
}
?>
