<?php
if (preg_match('#^https?://download[0-9]+\.mediafire\.com/#i', $url)) {
	$link = $url;
	$cookie = "";
	$this->cookie = "";
	$size_name = Tools_get::size_name($link, $cookie);
	if ($size_name[0] > 0) {
		$filesize = $size_name[0];
		$filename = $size_name[1];
	} else {
		$filename = basename(parse_url($link, PHP_URL_PATH));
	}
}

if (!$link && (preg_match('#^https://([a-z0-9]+)\.mediafire\.com/#', $url) || preg_match('#^https://mediafire\.com/#', $url))){
	$account = trim($this->get_account('mediafire.com'));

	$data = $this->curl($url,"","","",1);
	if(preg_match ( '/ocation: (.*)/', $data, $linkpre))  $link = trim ($linkpre[1]);
	else if(stristr($data,"dh('');")) die($this->lang['reportpass']);
	elseif(stristr($data,"Copy file link to clipboard")) {
		$page = $this->cut_str($data, 'class="download_link"', "Follow MediaFire");
		if (preg_match('/href=["\'](https?:\/\/[^"\']+)/i', $page, $value)) $link = trim($value[1]);
		elseif (preg_match('/(https?:\/\/download[0-9]+\.mediafire\.com\/[^"\']+)/i', $page, $value)) $link = trim($value[1]);
	}
	
	$cookie = $this->GetCookies($data);
	$this->cookie = $cookie;


	if($link) {
		$size_name = Tools_get::size_name($link, $cookie);
		if($size_name[0] > 0 ){
			$filesize =  $size_name[0];
			$filename = $size_name[1];
		}
	}
	else {
		if(stristr($data,"6LextQUAAAAAALlQv0DSHOYxqF3DftRZxA5yebEe")) {
			$page = $this->curl("http://api.recaptcha.net/challenge?k=6LextQUAAAAAALlQv0DSHOYxqF3DftRZxA5yebEe","","");
			if(preg_match("%challenge : '(.*)'%U", $page, $matches)) 
				echo 'captcha code \''.trim($matches[1]).'\'';
			else echo '<font color=blue>'.$url.'</font> <font color=red>==&#9658; Authentication Required, pls contact admin@vinaget.us</font>';
			exit;
		}
		elseif(stristr($data,"This file is temporarily unavailable because")) {
			die('<center><b><font color=#00CC00>'.$url.'</font> <font color=red> ==&#9658; File too big ! </font><font color=#3399FF>when allowed only</font> <font color=#FFCC00>200 MB</font></b></center>');
		}
	}
}


/*
* Home page: http://vinaget.us
* Blog:	http://blog.vinaget.us
* Script Name: Vinaget 
* Version: 2.6.3
* Created: ..:: [H] ::..
*/
?>
