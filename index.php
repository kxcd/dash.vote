<?php declare(strict_types=1);


// For determining the time taken to generate this page.
$start_time = microtime(true);


/**
	Method to execute a command in the terminal
	Uses :
	
	1. system
	2. passthru
	3. exec
	4. shell_exec

*/
function terminal(string $command):array{
	//system
	if(function_exists('system')){
		ob_start();
		system($command , $return_var);
		$output = ob_get_contents();
		ob_end_clean();
	}
	//passthru
	else if(function_exists('passthru')){
		ob_start();
		passthru($command , $return_var);
		$output = ob_get_contents();
		ob_end_clean();
	}	
	//exec
	else if(function_exists('exec')){
		exec($command , $output , $return_var);
		$output = implode("n" , $output);
	}
	//shell_exec
	else if(function_exists('shell_exec')){
		$output = shell_exec($command) ;
	}else{
		$output = 'Command execution not possible on this system';
		$return_var = 1;
	}
	
	return array('output' => $output , 'status' => $return_var);
}

//  !!!!  This function needs the GMP extension. !!!!
//   sudo apt install php8.3-gmp
function base58_encode(string $input):string{
	$alphabet = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
	$base_count = strlen($alphabet);
	$encoded = '';
	if($input==='')return $encoded;
	$int_val = gmp_init(bin2hex($input), 16);

	// Encode integer to base58
	while(gmp_cmp($int_val, $base_count) >= 0){
		list($int_val, $mod) = gmp_div_qr($int_val, $base_count);
		$encoded = $alphabet[gmp_intval($mod)] . $encoded;
	}
	if(gmp_cmp($int_val, 0) > 0){
		$encoded = $alphabet[gmp_intval($int_val)] . $encoded;
	}

	// Preserve leading zeros
	for($i = 0; $i < strlen($input) && $input[$i] === "\0"; $i++){
		$encoded = $alphabet[0] . $encoded;
	}

	return $encoded;
}




// To access masternode information, eg collateral hash and idex.
function open_db_stats():?SQLite3{
	try{
		$db = new SQLite3('/var/www/html/dash-stats/.stats.db',SQLITE3_OPEN_READONLY);
	}catch(Exception $e){
		error_log("dash.vote page: Caught exception when loading stats.db: ".$e->getMessage(),0);
		return null;
	}
	$db->busyTimeout(2000);
	if(!$db->querySingle('SELECT count(1) FROM stats')){
		echo "Error accessing stats database...";
		error_log("dash.vote page: Error accessing stats database",0);
		return null;
	}
	return $db;
}




// The contract usernames are contested in, and the one moderation seats are contested in.
const DPNS_CONTRACT_ID='GWRSAVFMjXx8HpQFaNJMqBV7MBgMK4br5UESsB4S31Ec';
const CHARTERS_CONTRACT_ID='EG7RGfV8fDTayC2FyVr8HwdpJh3fXDbVztcfE94UmN88';

// Everything that comes from the network goes through this before it is printed.
function h(string $text):string{
	return htmlspecialchars($text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
}

// Keeps the resource list narrow: an identifier is shown by its first characters.
function shorten(string $text):string{
	return strlen($text)>20?substr($text,0,8).'...':$text;
}

// Reads one unsigned number of a serialized vote poll at $pos and moves $pos past it.
// Null when the data ends early or the number does not fit.
function readNumber(string $binary, int& $pos):?int{
	if($pos>=strlen($binary))return null;
	$first=ord($binary[$pos++]);
	if($first<251)return $first;
	$size=array(251=>2,252=>4,253=>8)[$first]??null;
	if($size===null||$pos+$size>strlen($binary))return null;
	$number=hexdec(bin2hex(substr($binary,$pos,$size)));
	$pos+=$size;
	return is_int($number)?$number:null;
}

// Reads $len bytes at $pos, or the bytes of a length-prefixed string when $len is left out.
function readBytes(string $binary, int& $pos, ?int $len=null):?string{
	$len??=readNumber($binary,$pos);
	if($len===null||$pos+$len>strlen($binary))return null;
	$bytes=substr($binary,$pos,$len);
	$pos+=$len;
	return $bytes;
}

// Reads one index value at $pos and returns it as text: a string as it is, bytes and
// identifiers in base58, a number in decimal. Null for a kind of value this page does not read.
function readIndexValue(string $binary, int& $pos):?string{
	switch(readNumber($binary,$pos)){
		case 18: return readBytes($binary,$pos);
		case 0: case 2: case 4: case 6: $number=readNumber($binary,$pos); return $number===null?null:(string)$number;
		// A signed number is stored as twice its value, or twice its distance below zero less one.
		case 1: case 3: case 5: case 7: $number=readNumber($binary,$pos); return $number===null?null:(string)($number&1?-($number>>1)-1:$number>>1);
		case 8: $bytes=readBytes($binary,$pos,1); return $bytes===null?null:(string)ord($bytes);
		case 19: $bytes=readBytes($binary,$pos,1); return $bytes===null?null:($bytes==="\0"?'false':'true');
		case 10: $bytes=readBytes($binary,$pos); break;
		case 11: $bytes=readBytes($binary,$pos,20); break;
		case 12: case 16: $bytes=readBytes($binary,$pos,32); break;
		case 13: $bytes=readBytes($binary,$pos,36); break;
		default: return null;
	}
	return $bytes===null?null:base58_encode($bytes);
}

/*
 * Reads one entry of serializedVotePolls. Returns null for a poll that is not a contest over a
 * document (a yes/no poll, say) or that this page can not read, so nothing is ever shown as raw bytes.
 * ['fetch'] string 'what the fetch GET parameter carries to select this contest'
 * ['label'] string 'short text for the resource list, not escaped'
 * ['title'] string 'the same in full, not escaped'
 * ['normalised'] string 'the normalised name, for a contested username only'
 * ['contractId'] string 'base64' ['documentType'] string ['indexName'] string
 * ['indexValues'] array 'each index value in base64, as the vote queries take them'
 */
function readVotePoll(string $base64_str):?array{
	$binary=base64_decode($base64_str,true);
	if($binary===false)return null;
	$pos=0;
	// 0 is a contest over a document.
	if(readNumber($binary,$pos)!==0)return null;
	$contractId=readBytes($binary,$pos,32);
	$documentType=readBytes($binary,$pos);
	$indexName=readBytes($binary,$pos);
	$count=readNumber($binary,$pos);
	if($contractId===null||$documentType===null||$indexName===null||$count===null)return null;
	$indexValues=array();
	$shown=array();
	for($i=0;$i<$count;$i++){
		$start=$pos;
		$text=readIndexValue($binary,$pos);
		if($text===null)return null;
		array_push($shown,$text);
		array_push($indexValues,base64_encode(substr($binary,$start,$pos-$start)));
	}
	if($pos!==strlen($binary))return null;
	$contract=base58_encode($contractId);
	$poll=array('contractId'=>base64_encode($contractId),'documentType'=>$documentType,'indexName'=>$indexName,'indexValues'=>$indexValues);
	// "EgRkYXNo" is the text "dash", and the name after it is a text as well (18).
	if($contract===DPNS_CONTRACT_ID&&$documentType==='domain'&&$indexName==='parentNameAndLabel'&&$count===2&&$indexValues[0]==='EgRkYXNo'&&ord($binary[$start])===18){
		// A username. Its links stay what they always were.
		$poll['fetch']=$indexValues[1];
		$poll['normalised']=$shown[1];
		$poll['label']=$poll['title']=$shown[1];
		return $poll;
	}
	// Any other contest is selected by the ID Platform gives its poll: the hash of the contest, less the leading 0.
	$poll['fetch']=base58_encode(hash('sha256',hash('sha256',substr($binary,1),true),true));
	if($contract===CHARTERS_CONTRACT_ID&&$documentType==='electedCharter'&&$count===1){
		$poll['label']='Moderation seat of '.shorten($shown[0]);
		$poll['title']='the moderation seat of contract '.$shown[0];
	}else{
		$poll['label']=$documentType.': '.implode(', ',array_map('shorten',$shown));
		$poll['title']=$documentType.' '.implode(', ',$shown).' in contract '.$contract;
	}
	return $poll;
}

// The arguments that name a contest to .contestedResources.sh.
function pollArgs(array $poll):string{
	$args=array($poll['contractId'],$poll['documentType'],$poll['indexName'],...$poll['indexValues']);
	return implode(' ',array_map('escapeshellarg',$args));
}

// A helper function to pull the name from a contest resource document.
function getNameFromDocument(string $base64_str, string $normalised): string {
	$binary = base64_decode($base64_str);
	$len = strlen($normalised);
	// label, normalizedLabel, "dash", "dash" are each stored as <length byte><text>
	$pos = strpos($binary, chr($len) . $normalised . "\x04dash\x04dash");
	if ($pos === false || $pos <= $len || $binary[$pos - $len - 1] !== chr($len))
		return $normalised;
	$label = substr($binary, $pos - $len, $len);
	return strtr(strtolower($label), 'oil', '011') === $normalised ? $label : $normalised;
}

// Returns the open contests, the first to end first. Each is what readVotePoll returns, plus
// ['timestamp'] int 'when its voting ends, in milliseconds'.
function getVotingEndDates():array{
	$timems=0;
	$polls=array();
	do{
		$count=0;
		$res = terminal("./.contestedResources.sh getVotingEndDates ".$timems);
		if($res['status']!=0)break;
		$json=(json_decode($res['output'],true));
		if(!isset($json))break;
		foreach($json as $arr){
			$timems=(int)$arr['timestamp'];
			// Several polls can end at the same time.
			foreach($arr['serializedVotePolls']??array() as $serialized){
				$poll=readVotePoll($serialized);
				if($poll===null)continue;
				$poll['timestamp']=$timems;
				// Keyed so that a poll a second page repeats is kept once.
				$polls['poll '.$poll['fetch']]=$poll;
			}
			$count++;
		}
	}while($count===100);
	uasort($polls,fn($a,$b)=>$a['timestamp']<=>$b['timestamp']);
	return array_values($polls);
}

// The open contests, sorted by voting timestamp.
$mergedArr=getVotingEndDates();
//echo '<pre>';var_dump($mergedArr);echo '</pre>';die;


/*
 * Returns an array or null.
 * ['name'] string 'nice name for title, escaped'
 * ['isName'] bool 'whether the contest is for a username'
 * ['abstainVoteTally'] int 'number of votes to abstain'
 * ['lockVoteTally'] int 'the number of votes to withhold the username'
 * ['contenders'] array 'null if none, otherwise list of contenders and their vote tally'
 * ['contenders']['contenderName'](voteTally=>int,votes=>array of identities)
 * ['allForVotesTally'] int 'The sum of all the contenders votes'
 * ['votingEndDate'] int 'The end date of the voting.'
 */
function fetchVotes(string $for, array& $mergedArr):?array{
	$data=array();
	foreach ($mergedArr as $arr) {
		if ($arr["fetch"] === $for) {
			$poll = $arr;
			break;
		}
	}
	// In case the user enters some bullshit in the GET string, we won't have a match, so return null.
	if(!isset($poll))return null;
	$pollArgs=pollArgs($poll);
	$data['votingEndDate']=(int)($poll['timestamp']/1000);
	$data['isName']=isset($poll['normalised']);
	$data['name']=h($poll['title']);
	$data['contenders']=array();
	$res = terminal("./.contestedResources.sh fetchVotes ".$pollArgs);
	if($res['status']!=0)return null;
	// Returns array(3)  ["contenders"] which is an array,  ["abstainVoteTally"] int, ["lockVoteTally"] int.
	// A tally the node did not send counts as zero.
	$votesJson=(json_decode($res['output'],true));
	if(!isset($votesJson["contenders"]))return null;
	$data['abstainVoteTally']=$votesJson['abstainVoteTally']??0;
	$data['lockVoteTally']=$votesJson['lockVoteTally']??0;

	$voteTally=0;
	foreach($votesJson["contenders"] as $arr){
		$identifier=base58_encode(base64_decode($arr["identifier"]));
		$document=$arr['document']??'';
		// A username is shown as its first contender wrote it.
		if ($data['isName'] && !$data['contenders'])
			$data['name'] = h(getNameFromDocument($document, $poll['normalised']));
		$voteCount=$arr['voteCount']??0;
		$voteTally+=$voteCount;

		$votesArr=array();
		if($voteCount>0){
			// Now to the list of voters for this contender on this resource.
			$res=terminal("./.contestedResources.sh getContestantVotes ".escapeshellarg($arr["identifier"])." ".$pollArgs);
			if($res['status']==0)
				$votesArr=explode("\n", trim($res['output']));
		}
		array_push($data['contenders'],array($identifier=>array('voteTally'=>$voteCount,'votes'=>$votesArr)));
	}
	$data['allForVotesTally']=$voteTally;
	$data['abstainVotes']=array();
	if($data['abstainVoteTally']>0){
		$res=terminal("./.contestedResources.sh getAbstainVotes ".$pollArgs);
		if($res['status']==0)
			$data['abstainVotes']=explode("\n", trim($res['output']));
	}
	$data['lockVotes']=array();	
	if($data['lockVoteTally']>0){
		$res=terminal("./.contestedResources.sh getLockVotes ".$pollArgs);
		if($res['status']==0)
			$data['lockVotes']=explode("\n", trim($res['output']));
	}
	return $data;
}

// To-Do, replace this function with a lookup to the Dash-stats database for the latest recorded collatHashIndex for the protx.
function getCollateralHashIndexForProtxOld(string $mnProtxHash):string{
	$res=terminal("/opt/dash/bin/dash-cli -conf=/etc/dash.conf protx info ".$mnProtxHash);
	if($res['status']==0){
		$json=json_decode($res['output'], true);
		$mnCollatHashIndex=$json['collateralHash'].'-'.$json['collateralIndex'];
	}else $mnCollatHashIndex="";
	return $mnCollatHashIndex;
}


function getCollateralHashIndexForProtx(string $mnProtxHash, ?SQLite3& $db):string{
	if(!$db)return getCollateralHashIndexForProtxOld($mnProtxHash);
	$stmt = $db->prepare("select collateral_hash||'-'||collateral_hash_index tx_hash_index from masternodes m join masternode_id_run_date j on j.id=m.id where j.run_date=(select max(run_date) from stats) and protx_hash=:protx_hash");
	$stmt->bindValue(':protx_hash', $mnProtxHash, SQLITE3_TEXT);
	$res = $stmt->execute();
	$row = $res->fetchArray(SQLITE3_ASSOC);
	return $row['tx_hash_index'];
}


/*
 * It will be better if we gather the facts need about the page before trying to render it.
**/

// Is this is a GET call?
// set $contestedResource in case this is a GET call, leave it empty otherwise.
if(isset($_GET['fetch'])){
	$contestedResource=filter_var($_GET['fetch'],FILTER_SANITIZE_FULL_SPECIAL_CHARS,FILTER_FLAG_STRIP_LOW|FILTER_FLAG_STRIP_HIGH);
	$contestedResource = preg_replace("/[^a-zA-Z0-9=]+/", "",$contestedResource);
	if(strlen($contestedResource)<2)
		$contestedResource=null;
}

if(isset($contestedResource))
	$fetchedVotesArr=fetchVotes($contestedResource, $mergedArr);
//if(isset($contestedResource)){echo '<pre>';print_r($fetchedVotesArr);echo '</pre>';die;}


?>
<!DOCTYPE html>
<html lang="en">
<head>
	<meta charset="UTF-8">
	<meta name="description" content="Dash Vote! An exciting new initiative from the MNOwatch team.">
	<link rel="icon" type="image/png" href="images/favicon.png">
	<link rel="stylesheet" type="text/css" href="style.css">
<?php
	if(isset($fetchedVotesArr)&&$fetchedVotesArr['abstainVoteTally']+$fetchedVotesArr['lockVoteTally']+$fetchedVotesArr['allForVotesTally']>0){
		echo "\t".'<link rel="stylesheet" type="text/css" href="modal.css">'."\n";
		echo "\t".'<script src="modal.js" defer></script>'."\n";
		// Also, take this chance to create a database handle to fetch collateral hashes since we know we will need it later.
		$db=open_db_stats();
	}
?>
	<title>Dash Vote! - Under Construction!</title>
<body>
	<!--<div>-->
		&#128679; &#128679; &#128679; &#128679;&#128119;&#127998; &#128516; &#128525; &#128151;&#128119;&#127998;&#128679; &#128679; &#128679; &#128679;
		<h1>Contested Resources</h1>
		<div class="notice">
			&#128161;Communicate with the Masternodes operators to improve your chances of winning your username by replying to this <a href="https://www.dash.org/forum/index.php?threads/contested-usernames-view-discuss-gain-support.55367/">forum thread</a>, or joining the <a href="http://staydashy.com/">Discord</a>, or posting to the <a href="https://www.reddit.com/r/dashpay/">r/Dashpay subreddit</a> and telling them your Identity ID and chosen name.
		</div>
		<div class="flex-container">
		<div><p>Resources</p>
		<ul>
<?php 
foreach($mergedArr as $value){
	$link="href=\"?fetch=".h($value['fetch'])."\">".h($value['label'])."</a></li>\n";
	// The full text of a label that was shortened.
	if($value['title']!==$value['label'])$link="title=\"".h($value['title'])."\" ".$link;
	if(isset($_GET['fetch'])&&$_GET['fetch']===$value['fetch'])
		echo "\t\t\t<li><a class=\"selected\" ".$link;
	else
		echo "\t\t\t<li><a ".$link;
}
?>
		</ul>
		</div><div>
<?php
	if(isset($fetchedVotesArr)){
		echo "\t\t<p>Votes for ".$fetchedVotesArr['name']."</p>\n";
		foreach($fetchedVotesArr['contenders'] as $contender){
			foreach($contender as $key=>$value){
				$addModalClass="";
				if($value['voteTally']>0)$addModalClass='onclick="e=document.getElementById(\''.$key.'\');e.style.display=\'block\';" class="open-modal"';
				echo "\t\t<a href=\"https://platform-explorer.com/identity/".$key."\">".$key."</a><span ".$addModalClass." title=\"Votes for this identity\">".$value['voteTally']."</span>\n";
			}
		}
		if($fetchedVotesArr['abstainVoteTally']>0)
			$addModalClass='onclick="e=document.getElementById(\'abstain\');e.style.display=\'block\';" class="open-modal"';
		else
			$addModalClass="";
		echo "\t\t<p>Abstain: <span ".$addModalClass.">".$fetchedVotesArr['abstainVoteTally']."</span></p>\n";
		if($fetchedVotesArr['lockVoteTally']>0)
			$addModalClass='onclick="e=document.getElementById(\'withhold\');e.style.display=\'block\';" class="open-modal"';
		else
			$addModalClass="";
		echo "\t\t<p>Withhold: <span ".$addModalClass.">".$fetchedVotesArr['lockVoteTally']."</span></p>\n";
		// When a contest stops taking contenders is known for a username only: other contracts set their own time.
		if($fetchedVotesArr['isName']){
			echo "\t\t<p>";
			$oneWeek=60*60*24*8;	// I don't know why this calc works better.
			$timeRemaining=$fetchedVotesArr['votingEndDate']-$oneWeek-time();
			if($timeRemaining>0)
				echo "The ability to <a title=\"You can try to purchase this name also. The votes will decide who gets it.\" href=\"#\">contest this resource</a> ends in ".date('d',$timeRemaining)." days and ".date('H',$timeRemaining)." hours, ".date('i',$timeRemaining)." mins ".date('s',$timeRemaining)." seconds.";
			else
				echo "The time to contest this resource has passed.";
			echo "\t\t</p>\n";
		}
		echo "\t\t<p>Voting ends on ".date('Y/m/d H:i:s',$fetchedVotesArr['votingEndDate']).".</p>\n";
		foreach($fetchedVotesArr['contenders'] as $contender){
			foreach($contender as $key=>$value){
				if($value['voteTally']>0){
					// Get the votes.
					//$votes=implode("<br>", $value['votes']);
					$votes="";
					foreach($value['votes'] as $masternode){
						$mnB58=base58_encode(base64_decode($masternode));
						$mnProtxHash=bin2hex(base64_decode($masternode));
						$mnCollatHashIndex=getCollateralHashIndexForProtx($mnProtxHash, $db);
						$votes=$votes."\t\t\t\t".'<div class="flex-container"><div class="truncate"><a title="Go to Platform Explorer" href="https://platform-explorer.com/identity/'.$mnB58.'">'.$mnB58.'</a></div><div class="truncate"><a title="Check the votes on MNOwatch" href="https://mnowatch.org/getvotes/?collatHI='.$mnCollatHashIndex.'">'.$mnCollatHashIndex."</a></div></div>\n";
					}

					// We need a modal for this $key.
					echo "\t\t".'<div id="'.$key.'" class="modal">'."\n";
					echo "\t\t\t".'<div class="modal-content">'."\n\t\t\t\t".'<div class="modal-header">'."\n";
					echo "\t\t\t\t\t".'<span onclick="this.parentElement.parentElement.parentElement.style.display=\'none\';" class="close-modal">&times;</span>'."\n";
					echo "\t\t\t\t\t<h2>Votes for contender ".substr($key,0,4)."... to win ".$fetchedVotesArr['name']."</h2>\n";
					echo "\t\t\t\t</div>\n";
					echo "\t\t\t".'<div class="modal-body">'."\n";
					echo $votes;
					echo "\t\t\t</div>\n";
					echo "\t\t</div></div>\n";
				}
			}
		}
		// Display abstain and withhold(lock) modal.
		if($fetchedVotesArr['abstainVoteTally']>0){
			$votes="";
			foreach($fetchedVotesArr['abstainVotes'] as $masternode){
				$mnB58=base58_encode(base64_decode($masternode));
				$mnProtxHash=bin2hex(base64_decode($masternode));
				$mnCollatHashIndex=getCollateralHashIndexForProtx($mnProtxHash, $db);
				$votes=$votes."\t\t\t\t".'<div class="flex-container"><div class="truncate"><a title="Go to Platform Explorer" href="https://platform-explorer.com/identity/'.$mnB58.'">'.$mnB58.'</a></div><div class="truncate"><a title="Check the votes on MNOwatch" href="https://mnowatch.org/getvotes/?collatHI='.$mnCollatHashIndex.'">'.$mnCollatHashIndex."</a></div></div>\n";
			}
			echo "\t\t".'<div id="abstain" class="modal">'."\n";
			echo "\t\t\t".'<div class="modal-content">'."\n\t\t\t\t".'<div class="modal-header">'."\n";
			echo "\t\t\t\t\t".'<span onclick="this.parentElement.parentElement.parentElement.style.display=\'none\';" class="close-modal">&times;</span>'."\n";
			echo "\t\t\t\t\t<h2>Votes to abstain from ".$fetchedVotesArr['name']."</h2>\n";
			echo "\t\t\t\t</div>\n";
			echo "\t\t\t".'<div class="modal-body">'."\n";
			echo $votes;
			echo "\t\t\t</div>\n";
			echo "\t\t</div></div>\n";
		}
		if($fetchedVotesArr['lockVoteTally']>0){
			$votes="";
			foreach($fetchedVotesArr['lockVotes'] as $masternode){
				$mnB58=base58_encode(base64_decode($masternode));
				$mnProtxHash=bin2hex(base64_decode($masternode));
				$mnCollatHashIndex=getCollateralHashIndexForProtx($mnProtxHash, $db);
				$votes=$votes."\t\t\t\t".'<div class="flex-container"><div class="truncate"><a title="Go to Platform Explorer" href="https://platform-explorer.com/identity/'.$mnB58.'">'.$mnB58.'</a></div><div class="truncate"><a title="Check the votes on MNOwatch" href="https://mnowatch.org/getvotes/?collatHI='.$mnCollatHashIndex.'">'.$mnCollatHashIndex."</a></div></div>\n";
			}
			echo "\t\t".'<div id="withhold" class="modal">'."\n";
			echo "\t\t\t".'<div class="modal-content">'."\n\t\t\t\t".'<div class="modal-header">'."\n";
			echo "\t\t\t\t\t".'<span onclick="this.parentElement.parentElement.parentElement.style.display=\'none\';" class="close-modal">&times;</span>'."\n";
			echo "\t\t\t\t\t<h2>Votes to withhold ".$fetchedVotesArr['name']." from contenders.</h2>\n";
			echo "\t\t\t\t</div>\n";
			echo "\t\t\t".'<div class="modal-body">'."\n";
			echo $votes;
			echo "\t\t\t</div>\n";
			echo "\t\t</div></div>\n";
		}
	}
	if(isset($fetchedVotesArr)&&$fetchedVotesArr['abstainVoteTally']+$fetchedVotesArr['lockVoteTally']+$fetchedVotesArr['allForVotesTally']>0)
		$db->close();
?>
		</div></div>
		&#128119;&#127997; &#128679; &#128119;&#127997; &#128679; &#128119;&#127997;&#128679; &#128119;&#127997;&#128679; &#128119;&#127997;&#128679; &#128119;&#127997;&#128679; &#128119;&#127997;
	<!--</div>-->
	<div>
		<a title="Dash" href="https://dash.org/">[dash.org]</a>
		<a title="Info on Dash PoW chain" href="https://mnowatch.org/">[mnowatch.org]</a>
		<a title="Run Dash Platform on a Masternode" href="https://github.com/dashpay/platform">[dash platform]</a>
		<a title="Convert Platform credits into Dash!" href="https://github.com/dashpay/dash-evo-tool/releases">[dash evo tool]</a>
	</div>
<footer><?php printf("Page generated in : %0.2f seconds.\n", microtime(true) - $start_time); ?></footer>
</body>
</html>

