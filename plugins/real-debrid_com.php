<?php
$account = trim($this->get_account('real-debrid.com'));
$bearer = '';
if (stripos($account, 'bearer:') === 0) {
	$bearer = trim(substr($account, 7));
	$account = '';
	$cookie = '';
}
if (stristr($account,':')) list($user, $pass) = explode(':',$account);
else $cookie = $account;
if(empty($account)==false || ($cookie && $aut) || $bearer){
	for ($j=0; $j < 2; $j++){		
		if(strpos($url,"|")) {
			$linkpass = explode('|', $url, 2); 
			$url = $linkpass[0]; $pass = $linkpass[1];
		}
         if (!$bearer) {
             $data =  $this->curl("https://real-debrid.com",$cookie,"","");
		     $trn = trim(strip_tags($this->cut_str($data,"return '","';}")));
	         $tok = trim(strip_tags($this->cut_str($data,"useAPISpecsfromAPIrealdebridCOM + '","'")));
             $bearer = $trn.$tok;
         }
         $h = array(
             "Accept: */*",
             "Origin: https://real-debrid.com",
             "Content-Type: application/x-www-form-urlencoded",
             "Authorization: Bearer ".$bearer,
         );
		 if ($cookie) $this->save_cookies("real-debrid.com",$cookie);
		 $this->cookie = $cookie;
	     $post = http_build_query(array('link' => $url, 'password' => $pass), '', '&');
	     $data = $this->curl('https://app.real-debrid.com/rest/1.0/unrestrict/link', $this->cookie, $post, "", 0,0,'https://real-debrid.com/',0,$h);
		$page = json_decode($data, true);
		if (stristr($data,'Dedicated server detected'))  {
			die('<span class="list">Dead ❌ '.$url.' </span><span class="report"> ==► Dedicated server detected, you are not allowed to generate a link</span><br>');
		}
		elseif(isset($page['error']))  die('<font color=red>'.$page['error'].'</font>');
		elseif(isset($page['id'])){
		    $filename = $page['filename'];
		    $link = $page['download'];
			$size_name = Tools_get::size_name($link, $cookie);
			if($size_name[0] > 200 ) $filesize = $size_name[0];
			else $link='';
			break;
		}
		else {
			$cookie = "";
			$this->save_cookies("real-debrid.com","");
		}
	}
}
/*
* Home page: http://vinaget.us
* Blog:	http://blog.vinaget.us
* Script Name: Vinaget 
* Version: 2.6.3
* Created: ..:: [H] ::..
* Update: bywarrior
* Date: 05/01/2021
*/
?>
