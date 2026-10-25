<?php
if (!function_exists('byw_youtube_extract_json')) {
	function byw_youtube_extract_json($html, $marker) {
		$pos = strpos($html, $marker);
		if ($pos === false) return null;
		$start = strpos($html, '{', $pos);
		if ($start === false) return null;

		$depth = 0;
		$in_string = false;
		$escape = false;
		$len = strlen($html);

		for ($i = $start; $i < $len; $i++) {
			$ch = $html[$i];
			if ($in_string) {
				if ($escape) {
					$escape = false;
				} elseif ($ch === '\\') {
					$escape = true;
				} elseif ($ch === '"') {
					$in_string = false;
				}
				continue;
			}

			if ($ch === '"') {
				$in_string = true;
			} elseif ($ch === '{') {
				$depth++;
			} elseif ($ch === '}') {
				$depth--;
				if ($depth === 0) {
					return substr($html, $start, $i - $start + 1);
				}
			}
		}

		return null;
	}

	function byw_youtube_video_id($url) {
		$parts = parse_url($url);
		if (empty($parts['host'])) return '';
		$host = strtolower($parts['host']);
		$path = isset($parts['path']) ? trim($parts['path'], '/') : '';

		if (strpos($host, 'youtu.be') !== false) {
			return preg_replace('/[^A-Za-z0-9_-].*$/', '', $path);
		}

		if (!empty($parts['query'])) {
			parse_str($parts['query'], $query);
			if (!empty($query['v'])) return preg_replace('/[^A-Za-z0-9_-]/', '', $query['v']);
		}

		if (preg_match('#^(shorts|embed|live|v)/([A-Za-z0-9_-]+)#', $path, $match)) {
			return $match[2];
		}

		return '';
	}

	function byw_youtube_formats($player_response) {
		$formats = array();
		if (!empty($player_response['streamingData']['formats']) && is_array($player_response['streamingData']['formats'])) {
			$formats = array_merge($formats, $player_response['streamingData']['formats']);
		}
		if (!empty($player_response['streamingData']['adaptiveFormats']) && is_array($player_response['streamingData']['adaptiveFormats'])) {
			$formats = array_merge($formats, $player_response['streamingData']['adaptiveFormats']);
		}
		return $formats;
	}

	function byw_youtube_unique_formats($formats) {
		$out = array();
		$seen = array();
		foreach ($formats as $format) {
			$key = !empty($format['itag']) ? 'itag:' . $format['itag'] : md5(json_encode($format));
			if (isset($seen[$key])) continue;
			$seen[$key] = true;
			$out[] = $format;
		}
		return $out;
	}

	function byw_youtube_player_url($html) {
		if ($html && preg_match('/"jsUrl":"([^"]+)"/', $html, $match)) {
			$path = stripcslashes($match[1]);
			return preg_match('#^https?://#', $path) ? $path : 'https://www.youtube.com' . $path;
		}
		if ($html && preg_match('/"PLAYER_JS_URL":"([^"]+)"/', $html, $match)) {
			$path = stripcslashes($match[1]);
			return preg_match('#^https?://#', $path) ? $path : 'https://www.youtube.com' . $path;
		}
		if ($html && preg_match('#<script[^>]+src="([^"]+/base\.js)"#', $html, $match)) {
			$path = html_entity_decode($match[1], ENT_QUOTES);
			return preg_match('#^https?://#', $path) ? $path : 'https://www.youtube.com' . $path;
		}
		return '';
	}

	function byw_youtube_js_function_body($js, $name) {
		$needle = 'function ' . $name . '(';
		$pos = strpos($js, $needle);
		if ($pos === false && preg_match('/(?:var\s+)?' . preg_quote($name, '/') . '\s*=\s*function\s*\(/', $js, $match, PREG_OFFSET_CAPTURE)) {
			$pos = $match[0][1];
		}
		if ($pos === false) return '';
		$start = strpos($js, '{', $pos);
		if ($start === false) return '';
		$depth = 0; $in = false; $esc = false; $len = strlen($js);
		for ($i = $start; $i < $len; $i++) {
			$ch = $js[$i];
			if ($in) {
				if ($esc) $esc = false;
				elseif ($ch === '\\') $esc = true;
				elseif ($ch === $in) $in = false;
				continue;
			}
			if ($ch === '"' || $ch === "'") $in = $ch;
			elseif ($ch === '{') $depth++;
			elseif ($ch === '}') {
				$depth--;
				if ($depth === 0) return substr($js, $start + 1, $i - $start - 1);
			}
		}
		return '';
	}

	function byw_youtube_extract_sig_actions($js) {
		$fn = '';
		$patterns = array(
			'/\.sig\|\|([a-zA-Z0-9$]+)\(/',
			'/"signature",([a-zA-Z0-9$]+)\(/',
			'/set\([^,]+,\s*encodeURIComponent\(([a-zA-Z0-9$]+)\(/',
			'/\b([a-zA-Z0-9$]{2})=function\(a\)\{a=a\.split\(""\)/',
		);
		foreach ($patterns as $pattern) {
			if (preg_match($pattern, $js, $match)) {
				$fn = $match[1];
				break;
			}
		}
		if ($fn == '') return array();
		$body = byw_youtube_js_function_body($js, $fn);
		if ($body == '') return array();

		$obj = '';
		if (preg_match('/;([a-zA-Z0-9$]{2})\.[a-zA-Z0-9$]{2}\(a,\d+\)/', $body, $match)) {
			$obj = $match[1];
		}
		$obj_body = '';
		if ($obj && preg_match('/(?:var\s+)?' . preg_quote($obj, '/') . '\s*=\s*\{(.*?)\};/s', $js, $match)) {
			$obj_body = $match[1];
		}

		$method_types = array();
		if ($obj_body) {
			preg_match_all('/([a-zA-Z0-9$]+)\s*:\s*function\(a(?:,b)?\)\{([^}]+)\}/', $obj_body, $matches, PREG_SET_ORDER);
			foreach ($matches as $m) {
				if (strpos($m[2], 'reverse') !== false) $method_types[$m[1]] = 'reverse';
				elseif (strpos($m[2], 'splice') !== false) $method_types[$m[1]] = 'splice';
				elseif (strpos($m[2], 'var c=a[0]') !== false || strpos($m[2], 'a[0]=a[b%a.length]') !== false) $method_types[$m[1]] = 'swap';
			}
		}

		$actions = array();
		preg_match_all('/(?:' . ($obj ? preg_quote($obj, '/') . '\.' : '') . '([a-zA-Z0-9$]+)\(a(?:,(\d+))?\)|a\.reverse\(\)|a\.splice\(0,(\d+)\))/',
			$body, $matches, PREG_SET_ORDER);
		foreach ($matches as $m) {
			$text = $m[0];
			if (strpos($text, 'reverse') !== false) {
				$actions[] = array('reverse', 0);
			} elseif (strpos($text, 'splice') !== false) {
				$actions[] = array('splice', intval(!empty($m[3]) ? $m[3] : 0));
			} elseif (!empty($m[1]) && isset($method_types[$m[1]])) {
				$actions[] = array($method_types[$m[1]], intval(!empty($m[2]) ? $m[2] : 0));
			}
		}
		return $actions;
	}

	function byw_youtube_apply_sig_actions($sig, $actions) {
		$a = str_split($sig);
		foreach ($actions as $action) {
			if ($action[0] == 'reverse') {
				$a = array_reverse($a);
			} elseif ($action[0] == 'splice') {
				array_splice($a, 0, $action[1]);
			} elseif ($action[0] == 'swap' && count($a) > 0) {
				$b = $action[1] % count($a);
				$tmp = $a[0];
				$a[0] = $a[$b];
				$a[$b] = $tmp;
			}
		}
		return implode('', $a);
	}

	function byw_youtube_format_url($format, $sig_actions = array()) {
		if (!empty($format['url'])) {
			return $format['url'];
		}

		if (!empty($format['signatureCipher']) || !empty($format['cipher'])) {
			$cipher = !empty($format['signatureCipher']) ? $format['signatureCipher'] : $format['cipher'];
			parse_str($cipher, $cipher_data);
			if (!empty($cipher_data['url']) && (!empty($cipher_data['sig']) || !empty($cipher_data['signature']))) {
				$sp = !empty($cipher_data['sp']) ? $cipher_data['sp'] : 'signature';
				$sig = !empty($cipher_data['sig']) ? $cipher_data['sig'] : $cipher_data['signature'];
				return $cipher_data['url'] . (strpos($cipher_data['url'], '?') === false ? '?' : '&') . rawurlencode($sp) . '=' . rawurlencode($sig);
			}
			if (!empty($cipher_data['url']) && !empty($cipher_data['s']) && !empty($sig_actions)) {
				$sp = !empty($cipher_data['sp']) ? $cipher_data['sp'] : 'signature';
				$sig = byw_youtube_apply_sig_actions($cipher_data['s'], $sig_actions);
				return $cipher_data['url'] . (strpos($cipher_data['url'], '?') === false ? '?' : '&') . rawurlencode($sp) . '=' . rawurlencode($sig);
			}
		}

		return '';
	}

	function byw_youtube_rank_formats($formats, $require_audio_video, $sig_actions = array()) {
		$candidates = array();

		foreach ($formats as $format) {
			if (empty($format['url']) && (!empty($format['signatureCipher']) || !empty($format['cipher']))) {
				$cipher = !empty($format['signatureCipher']) ? $format['signatureCipher'] : $format['cipher'];
				parse_str($cipher, $cipher_data);
				if (!empty($cipher_data['url']) && (!empty($cipher_data['sig']) || !empty($cipher_data['signature']))) {
					$sp = !empty($cipher_data['sp']) ? $cipher_data['sp'] : 'signature';
					$sig = !empty($cipher_data['sig']) ? $cipher_data['sig'] : $cipher_data['signature'];
					$format['url'] = $cipher_data['url'] . (strpos($cipher_data['url'], '?') === false ? '?' : '&') . rawurlencode($sp) . '=' . rawurlencode($sig);
				}
			}
			$format_url = byw_youtube_format_url($format, $sig_actions);
			if ($format_url == '') continue;

			$mime = !empty($format['mimeType']) ? $format['mimeType'] : '';
			$has_audio = empty($format['audioQuality']) ? 0 : 1;
			$has_video = empty($format['height']) ? 0 : 1;
			if ($require_audio_video && (!$has_audio || !$has_video)) continue;

			$height = !empty($format['height']) ? intval($format['height']) : 0;
			$bitrate = !empty($format['bitrate']) ? intval($format['bitrate']) : 0;
			$is_mp4 = stripos($mime, 'video/mp4') !== false || stripos($mime, 'audio/mp4') !== false ? 1 : 0;
			$is_avc = stripos($mime, 'avc1') !== false || stripos($mime, 'mp4a') !== false ? 1 : 0;

			$tier = ($has_video && $has_audio) ? 1000000000 : ($has_video ? 500000000 : 100000000);
			$score = $tier + ($height * 100000) + ($is_mp4 * 25000) + ($is_avc * 10000) + intval($bitrate / 1000);
			$format['url'] = $format_url;
			$format['_score'] = $score;
			$candidates[] = $format;
		}

		usort($candidates, 'byw_youtube_compare_formats');
		return $candidates;
	}

	function byw_youtube_compare_formats($a, $b) {
		$a_score = isset($a['_score']) ? $a['_score'] : 0;
		$b_score = isset($b['_score']) ? $b['_score'] : 0;
		if ($a_score == $b_score) return 0;
		return ($a_score < $b_score) ? 1 : -1;
	}

	function byw_youtube_probe_url($client, $url, $referer) {
		$headers = array(
			'Range: bytes=0-0',
			'Accept-Encoding: identity',
		);
		$response = $client->curl_codex($url, '', null, '', 1, 0, $referer, 0, $headers);
		if (!is_string($response) || $response == '') return array(false, 0);

		if (!preg_match('#^HTTP/\d(?:\.\d)?\s+([0-9]{3})#im', $response, $status_match)) {
			return array(false, 0);
		}
		$status = intval($status_match[1]);
		if ($status != 200 && $status != 206) {
			return array(false, 0);
		}

		$filesize = 0;
		if (preg_match('/^Content-Range:\s*bytes\s+\d+-\d+\/([0-9]+)/im', $response, $match)) {
			$filesize = (float) $match[1];
		} elseif (preg_match('/^Content-Length:\s*([0-9]+)/im', $response, $match)) {
			$filesize = (float) $match[1];
		}

		return array(true, $filesize);
	}

	function byw_youtube_curl_probe($url, $cookie) {
		if (!function_exists('curl_init')) return array(false, 0);

		$headers = array('Accept-Encoding: identity');
		$clean_cookie = trim(preg_replace('/\r\n.*$/s', '', (string) $cookie));

		$ch = curl_init($url);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_HEADER, true);
		curl_setopt($ch, CURLOPT_NOBODY, true);
		curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
		curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/123.0.0.0 Safari/537.36');
		curl_setopt($ch, CURLOPT_REFERER, 'https://www.youtube.com/');
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
		curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
		curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
		curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
		curl_setopt($ch, CURLOPT_TIMEOUT, 20);
		if ($clean_cookie !== '') curl_setopt($ch, CURLOPT_COOKIE, $clean_cookie);
		$response = curl_exec($ch);
		$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		curl_close($ch);

		if ($response === false || ($code != 200 && $code != 206)) return array(false, 0);

		$filesize = 0;
		if (preg_match('/^Content-Range:\s*bytes\s+\d+-\d+\/([0-9]+)/im', $response, $match)) {
			$filesize = (float) $match[1];
		} elseif (preg_match('/^Content-Length:\s*([0-9]+)/im', $response, $match)) {
			$filesize = (float) $match[1];
		}

		return array(true, $filesize);
	}

	function byw_youtube_merge_cookies($a, $b) {
		$cookies = array();
		foreach (array($a, $b) as $cookie_string) {
			if (!$cookie_string) continue;
			$parts = explode(';', $cookie_string);
			foreach ($parts as $part) {
				$part = trim($part);
				if ($part == '' || strpos($part, '=') === false) continue;
				list($name, $value) = explode('=', $part, 2);
				$name = trim($name);
				if ($name == '' || preg_match('/^(path|domain|expires|max-age|secure|httponly|samesite)$/i', $name)) continue;
				$cookies[$name] = $value;
			}
		}

		$out = array();
		foreach ($cookies as $name => $value) {
			$out[] = $name . '=' . $value;
		}
		return implode('; ', $out);
	}

	function byw_youtube_header_cookie($cookie) {
		$cookie = trim($cookie);
		if ($cookie == '') {
			$cookie = 'BYWYT=1';
		}
		return $cookie
			. "\r\nUser-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/123.0.0.0 Safari/537.36"
			. "\r\nReferer: https://www.youtube.com/"
			. "\r\nAccept-Encoding: identity";
	}

	function byw_youtube_byw_probe($url, $cookie) {
		if (!$url || !preg_match('#^https?://#i', $url)) return array(false, 0);

		$schema = parse_url(trim($url));
		if (empty($schema['host'])) return array(false, 0);

		$host = $schema['host'];
		$scheme = isset($schema['scheme']) ? strtolower($schema['scheme']) : 'http';
		$port = isset($schema['port']) ? $schema['port'] : ($scheme == 'https' ? 443 : 80);
		$path = isset($schema['path']) && $schema['path'] !== '' ? $schema['path'] : '/';
		if (isset($schema['query']) && $schema['query'] !== '') {
			$path .= '?' . $schema['query'];
		}

		$transport = $scheme == 'https' ? 'ssl://' : '';
		$context = stream_context_create(array(
			'ssl' => array(
				'verify_peer' => false,
				'verify_peer_name' => false,
			),
		));
		$fp = @stream_socket_client($transport . $host . ':' . $port, $errno, $errstr, 20, STREAM_CLIENT_CONNECT, $context);
		if (!$fp) return array(false, 0);

		$request  = "GET {$path} HTTP/1.1\r\n";
		$request .= "User-Agent: Mozilla/5.0 (Windows NT 5.1; rv:12.0) Gecko/20100101 Firefox/12.0\r\n";
		$request .= "Host: {$host}\r\n";
		$request .= "Accept: */*\r\n";
		if ($cookie) $request .= "Cookie: {$cookie}\r\n";
		$request .= "Connection: Close\r\n\r\n";

		@stream_set_timeout($fp, 8);
		fputs($fp, $request);
		fflush($fp);

		$header = '';
		while (!feof($fp) && strpos($header, "\r\n\r\n") === false && strlen($header) < 65536) {
			$header .= fgets($fp, 8192);
			$info = stream_get_meta_data($fp);
			if (!empty($info['timed_out'])) break;
		}
		fclose($fp);

		if (!preg_match('#^HTTP/\d(?:\.\d)?\s+([0-9]{3})#i', $header, $status_match)) {
			return array(false, 0);
		}
		$status = intval($status_match[1]);
		if ($status != 200 && $status != 206) return array(false, 0);

		$filesize = 0;
		if (preg_match('/^Content-Range:\s*bytes\s+\d+-\d+\/([0-9]+)/im', $header, $match)) {
			$filesize = (float) $match[1];
		} elseif (preg_match('/^Content-Length:\s*([0-9]+)/im', $header, $match)) {
			$filesize = (float) $match[1];
		}

		return array(true, $filesize);
	}

	function byw_youtube_url_variants($url) {
		$urls = array($url);
		$schema = parse_url($url);
		if (!empty($schema['scheme']) && strtolower($schema['scheme']) == 'https' && !empty($schema['host']) && preg_match('#(^|\.)googlevideo\.com$#i', $schema['host'])) {
			$urls[] = 'http://' . substr($url, 8);
		}
		return array_unique($urls);
	}

	function byw_youtube_estimate_size($format, $player_response) {
		$bitrate = 0;
		if (!empty($format['bitrate']) && is_numeric($format['bitrate'])) {
			$bitrate = (float) $format['bitrate'];
		} elseif (!empty($format['averageBitrate']) && is_numeric($format['averageBitrate'])) {
			$bitrate = (float) $format['averageBitrate'];
		}

		$seconds = 0;
		if (!empty($player_response['videoDetails']['lengthSeconds']) && is_numeric($player_response['videoDetails']['lengthSeconds'])) {
			$seconds = (float) $player_response['videoDetails']['lengthSeconds'];
		} elseif (!empty($format['approxDurationMs']) && is_numeric($format['approxDurationMs'])) {
			$seconds = ((float) $format['approxDurationMs']) / 1000;
		}

		if ($bitrate > 0 && $seconds > 0) {
			return ceil(($bitrate * $seconds) / 8);
		}

		return 0;
	}

	function byw_youtube_innertube_clients($video_id, $visitor_data = '', $context_json = null) {
		$visionos_client = array(
			'clientName' => 'VISIONOS',
			'clientVersion' => '0.1',
			'deviceMake' => 'Apple',
			'deviceModel' => 'RealityDevice14,1',
			'osName' => 'visionOS',
			'osVersion' => '1.0.21N307',
			'hl' => 'en',
			'gl' => 'US',
		);
		$vr_client = array(
			'clientName' => 'ANDROID_VR',
			'clientVersion' => '1.60.19',
			'deviceMake' => 'Oculus',
			'deviceModel' => 'Quest 3',
			'osName' => 'Android',
			'osVersion' => '12L',
			'androidSdkVersion' => 32,
			'hl' => 'en',
			'gl' => 'US',
		);
		$ios_client = array(
			'clientName' => 'IOS',
			'clientVersion' => '20.03.02',
			'deviceMake' => 'Apple',
			'deviceModel' => 'iPhone16,2',
			'osName' => 'iPhone',
			'osVersion' => '18.2.1.22C161',
			'hl' => 'en',
			'gl' => 'US',
		);
		if ($visitor_data !== '') {
			$visionos_client['visitorData'] = $visitor_data;
			$vr_client['visitorData'] = $visitor_data;
			$ios_client['visitorData'] = $visitor_data;
		}

		$visionos_headers = array(
			'User-Agent: Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Safari/605.1.15',
			'X-YouTube-Client-Name: 101',
			'X-YouTube-Client-Version: 0.1',
			'Origin: https://www.youtube.com',
		);
		$vr_headers = array(
			'User-Agent: com.google.android.apps.youtube.vr.oculus/1.60.19 (Linux; U; Android 12L; eureka-user Build/SQ3A.220605.009.A1) gzip',
			'X-YouTube-Client-Name: 28',
			'X-YouTube-Client-Version: 1.60.19',
			'Origin: https://www.youtube.com',
		);
		$ios_headers = array(
			'User-Agent: com.google.ios.youtube/20.03.02 (iPhone16,2; U; CPU iOS 18_2_1 like Mac OS X;)',
			'X-YouTube-Client-Name: 5',
			'X-YouTube-Client-Version: 20.03.02',
			'Origin: https://www.youtube.com',
		);
		if ($visitor_data !== '') {
			$visionos_headers[] = 'X-Goog-Visitor-Id: ' . $visitor_data;
			$vr_headers[] = 'X-Goog-Visitor-Id: ' . $visitor_data;
			$ios_headers[] = 'X-Goog-Visitor-Id: ' . $visitor_data;
		}

		$clients = array(
			array(
				'payload' => json_encode(array(
					'context' => array('client' => $visionos_client),
					'videoId' => $video_id,
					'contentCheckOk' => true,
					'racyCheckOk' => true,
				)),
				'headers' => $visionos_headers,
			),
			array(
				'payload' => json_encode(array(
					'context' => array('client' => $vr_client),
					'videoId' => $video_id,
					'contentCheckOk' => true,
					'racyCheckOk' => true,
				)),
				'headers' => $vr_headers,
			),
			array(
				'payload' => json_encode(array(
					'context' => array('client' => $ios_client),
					'videoId' => $video_id,
					'contentCheckOk' => true,
					'racyCheckOk' => true,
				)),
				'headers' => $ios_headers,
			),
		);

		if ($context_json) {
			$clients[] = array(
				'payload' => '{"context":' . $context_json . ',"videoId":"' . $video_id . '","contentCheckOk":true,"racyCheckOk":true}',
				'headers' => array(
					'Origin: https://www.youtube.com',
				),
			);
		}

		return $clients;
	}

	function byw_youtube_format_label($format) {
		$has_audio = !empty($format['audioQuality']);
		$has_video = !empty($format['height']);
		if ($has_video) {
			$label = intval($format['height']) . 'p';
			if (!$has_audio) $label .= '-video';
			return $label;
		}
		if (!empty($format['qualityLabel'])) return preg_replace('/[^A-Za-z0-9]/', '', $format['qualityLabel']);
		if ($has_audio) return 'audio';
		return !empty($format['itag']) ? 'itag' . $format['itag'] : 'video';
	}

	function byw_youtube_format_ext($format) {
		if (!empty($format['mimeType']) && preg_match('#/(mp4|webm|3gpp)#i', $format['mimeType'], $match)) {
			return strtolower($match[1]);
		}
		return 'mp4';
	}

	function byw_youtube_format_size($format, $player_response, $probe_size) {
		if (!empty($format['contentLength']) && is_numeric($format['contentLength'])) {
			return (float) $format['contentLength'];
		}
		if ($probe_size > 0) return $probe_size;
		$size = byw_youtube_estimate_size($format, $player_response);
		return $size > 0 ? $size : 25 * 1024 * 1024;
	}
}

if (preg_match('#^https?://(www\.|m\.|music\.)?youtube\.com/(watch\?v=|shorts/|embed/|live/|v/)#i', $url)) {
	$url = trim($url);
	$video_id = byw_youtube_video_id($url);
	if ($video_id == '') {
		$report = $this->report($url, 'Invalid YouTube URL');
		return;
	}

	$watch_url = 'https://www.youtube.com/watch?v=' . rawurlencode($video_id);
	$embed_url = 'https://www.youtube.com/embed/' . rawurlencode($video_id);
	$youtube_cookie = $this->get_account('youtube.com');
	$player_response = null;
	$all_formats = array();
	$sig_actions = array();

	$visitor_data = '';
	$embed_page = $this->curl_codex($embed_url, $youtube_cookie, null, '', 1, 0, 'https://www.youtube.com/', 0, array(
		'Accept-Language: en-US,en;q=0.9,es;q=0.8',
	));
	if ($embed_page) {
		$youtube_cookie = byw_youtube_merge_cookies($youtube_cookie, $this->GetCookies($embed_page));
		if (preg_match('/"VISITOR_DATA":"([^"]+)"/', $embed_page, $vd_match)) {
			$visitor_data = $vd_match[1];
		}
	}

	$api_endpoint = 'https://www.youtube.com/youtubei/v1/player?prettyPrint=false';
	foreach (byw_youtube_innertube_clients($video_id, $visitor_data) as $client_cfg) {
		$api_response = $this->curl_codex($api_endpoint, $youtube_cookie, $client_cfg['payload'], '', 0, 1, $watch_url, 0, $client_cfg['headers']);
		$api_player = $api_response ? json_decode($api_response, true) : null;
		if (is_array($api_player) && !empty($api_player['streamingData'])) {
			if ($player_response === null) {
				$player_response = $api_player;
			}
			$client_formats = byw_youtube_formats($api_player);
			$all_formats = array_merge($all_formats, $client_formats);
			$has_direct_url = false;
			foreach ($client_formats as $cf) {
				if (!empty($cf['url'])) {
					$has_direct_url = true;
					break;
				}
			}
			if ($has_direct_url) {
				break;
			}
		}
	}

	if ($player_response === null || empty($all_formats)) {
		$headers = array(
			'Accept-Language: en-US,en;q=0.9,es;q=0.8',
			'Origin: https://www.youtube.com',
		);
		$page = $this->curl_codex($watch_url, '', null, '', 1, 0, 'https://www.youtube.com/', 0, $headers);
		$youtube_cookie = $page ? $this->GetCookies($page) : '';
		$json = $page ? byw_youtube_extract_json($page, 'ytInitialPlayerResponse') : null;
		if ($json) {
			$web_player = json_decode($json, true);
			if (is_array($web_player)) {
				if ($player_response === null) {
					$player_response = $web_player;
				}
				$all_formats = array_merge($all_formats, byw_youtube_formats($web_player));
			}
		}
		$player_js_url = byw_youtube_player_url($page);
		if ($player_js_url) {
			$player_js = $this->curl_codex($player_js_url, $youtube_cookie, null, '', 0, 0, 'https://www.youtube.com/', 0, array());
			if ($player_js) $sig_actions = byw_youtube_extract_sig_actions($player_js);
		}
	}

	if (!is_array($player_response)) {
		$report = $this->report($url, 'Could not read YouTube player data');
		return;
	}

	$status = !empty($player_response['playabilityStatus']['status']) ? $player_response['playabilityStatus']['status'] : '';
	if ($status && $status !== 'OK' && empty($all_formats)) {
		$reason = !empty($player_response['playabilityStatus']['reason']) ? $player_response['playabilityStatus']['reason'] : $status;
		$report = $this->report($url, $reason);
		return;
	}

	$all_formats = byw_youtube_unique_formats($all_formats);

	$selected_itag = '';
	$url_parts = parse_url($url);
	if (!empty($url_parts['query'])) {
		parse_str($url_parts['query'], $url_query);
		if (!empty($url_query['byw_itag'])) $selected_itag = preg_replace('/[^0-9]/', '', $url_query['byw_itag']);
	}

	$format = null;
	$probe_size = 0;
	$av_candidates = byw_youtube_rank_formats($all_formats, true, $sig_actions);
	$all_candidates = byw_youtube_rank_formats($all_formats, false, $sig_actions);
	$candidates = $all_candidates;

	if (strpos($url, 'byw_debug=1') !== false) {
		$debug = array();
		foreach ($all_formats as $fmt) {
			$debug[] = 'itag=' . (!empty($fmt['itag']) ? $fmt['itag'] : '?')
				. ' mime=' . (!empty($fmt['mimeType']) ? $fmt['mimeType'] : '?')
				. ' h=' . (!empty($fmt['height']) ? $fmt['height'] : '-')
				. ' q=' . (!empty($fmt['qualityLabel']) ? $fmt['qualityLabel'] : '-')
				. ' audio=' . (!empty($fmt['audioQuality']) ? $fmt['audioQuality'] : '-')
				. ' url=' . (!empty($fmt['url']) ? 'yes' : 'no')
				. ' cipher=' . ((!empty($fmt['signatureCipher']) || !empty($fmt['cipher'])) ? 'yes' : 'no');
		}
		echo '<pre>' . htmlspecialchars(implode("\n", $debug)) . '</pre>';
		return;
	}
	if (empty($candidates)) $candidates = $all_candidates;

	if ($selected_itag == '' && !isset($_GET['file'])) {
		$title_multi = !empty($player_response['videoDetails']['title']) ? $player_response['videoDetails']['title'] : 'youtube-video';
		$seen_itags = array();
		$seen_labels = array();
		$html = '';
		$base_url = !empty($this->self) ? rtrim($this->self, '/') . '/' : (function_exists('app_absolute_url') ? app_absolute_url('/') : '/');
		$remote_ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '127.0.0.1';

		foreach ($candidates as $candidate) {
			if (empty($candidate['itag']) || isset($seen_itags[$candidate['itag']])) continue;
			$seen_itags[$candidate['itag']] = true;

			$quality_multi = byw_youtube_format_label($candidate);
			$ext_multi = byw_youtube_format_ext($candidate);
			$label_key = $quality_multi . '.' . $ext_multi;
			if (isset($seen_labels[$label_key])) continue;
			$seen_labels[$label_key] = true;

			$exact_probe = 0;
			if (empty($candidate['contentLength']) && !empty($candidate['audioQuality']) && !empty($candidate['height'])) {
				list($ok_probe, $exact_probe) = byw_youtube_probe_url($this, $candidate['url'], $watch_url);
			}

			$filename_multi = Tools_get::convert_name($title_multi . '-' . $quality_multi . '.' . $ext_multi);
			$filesize_multi = (int) byw_youtube_format_size($candidate, $player_response, $exact_probe);
			$msize_multi = Tools_get::convertmb($filesize_multi);
			$itag_url = $watch_url . '&byw_itag=' . rawurlencode($candidate['itag']);
			$hash = md5($remote_ip . $itag_url);
			$job = array(
				'hash' => substr(md5($hash), 0, 10),
				'path' => substr(md5((string) mt_rand()), 0, 5),
				'filename' => urlencode($filename_multi),
				'size' => $filesize_multi,
				'msize' => $msize_multi,
				'mtime' => time(),
				'speed' => 0,
				'url' => urlencode($itag_url),
				'source_target' => $url,
				'source_plugin' => 'youtube_com',
				'owner' => $this->owner,
				'ip' => $remote_ip,
				'type' => 'direct',
				'directlink' => array(
					'url' => urlencode($candidate['url']),
					'cookies' => trim($youtube_cookie),
				),
			);
			$this->jobs[$hash] = $job;

			$linkdown = function_exists('build_proxy_download_url')
				? build_proxy_download_url($this->runtimeConfig ?? array(), (string) $job['hash'], $filename_multi, true, true)
				: ($base_url . 'dl/' . rawurlencode((string) $job['hash']) . '/' . rawurlencode(preg_replace('/[^A-Za-z0-9._-]+/', '_', 'Bywarrior_' . $filename_multi)));
			$html .= "<span class='shad'>Live ✅ <a title='click here to download' href='" . htmlspecialchars($linkdown, ENT_QUOTES) . "' style='TEXT-DECORATION: none' target='_blank'> <font color='#00CC00'>" . htmlspecialchars($filename_multi, ENT_QUOTES) . "</font> <font color='#FF66FF'>(" . htmlspecialchars($msize_multi, ENT_QUOTES) . ")</font></a></span><br>";
		}

		$unavailable = array();
		foreach ($all_formats as $format_info) {
			if (empty($format_info['itag']) || isset($seen_itags[$format_info['itag']])) continue;
			$seen_itags[$format_info['itag']] = true;
			$quality_info = byw_youtube_format_label($format_info);
			$ext_info = byw_youtube_format_ext($format_info);
			$unavailable[] = "<span class='shad'>Live ❌ <font color='#999999'>" . htmlspecialchars($title_multi . "-" . $quality_info . "." . $ext_info, ENT_QUOTES) . "</font> <font color='#FFCC00'>(sin URL directa)</font></span><br>";
		}
		if (!empty($unavailable) && $html == '') {
			$html .= implode('', $unavailable);
		}
		if ($html != '') {
			$this->save_jobs();
			echo $html;
			return;
		}
	}

	if (!empty($candidates)) {
		foreach ($candidates as $candidate) {
			if ($selected_itag != '' && (!isset($candidate['itag']) || (string) $candidate['itag'] !== (string) $selected_itag)) continue;
			$format = $candidate;
			list($ok, $candidate_size) = byw_youtube_probe_url($this, $format['url'], $watch_url);
			if ($ok) $probe_size = $candidate_size;
			break;
		}
	}

	if (!$format || empty($format['url'])) {
		$report = $this->report($url, 'No direct YouTube stream found');
		return;
	}

	$link = $format['url'];
	$cookie = byw_youtube_header_cookie($youtube_cookie);
	$this->cookie = $cookie;

	$title = 'youtube-video';
	if (!empty($player_response['videoDetails']['title'])) {
		$title = $player_response['videoDetails']['title'];
	}
	$ext = 'mp4';
	if (!empty($format['mimeType']) && preg_match('#/(mp4|webm|3gpp)#i', $format['mimeType'], $match)) {
		$ext = strtolower($match[1]);
	}
	$quality = '';
	if (!empty($format['height'])) {
		$quality = '-' . intval($format['height']) . 'p';
	} elseif (!empty($format['qualityLabel'])) {
		$quality = '-' . preg_replace('/[^A-Za-z0-9]/', '', $format['qualityLabel']);
	}
	$filename = Tools_get::convert_name($title . $quality . '.' . $ext);

	$filesize = 0;
	if (!empty($format['contentLength']) && is_numeric($format['contentLength'])) {
		$filesize = (float) $format['contentLength'];
	}
	if ($filesize <= 0 && $probe_size > 0) {
		$filesize = $probe_size;
	}
	if ($filesize <= 0) {
		$size_name = Tools_get::size_name($link, $cookie);
		if (!empty($size_name[0]) && $size_name[0] > 0) {
			$filesize = $size_name[0];
		}
	}
	if ($filesize <= 0) {
		$filesize = byw_youtube_estimate_size($format, $player_response);
	}
	if ($filesize <= 0) {
		$filesize = 25 * 1024 * 1024;
	}
}
?>
