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




// A helper function to extract the normalised name from the serializedVotePolls data.
function getNameFromBase64(string $base64_str):string{
	$binary=base64_decode($base64_str);
	$hex=bin2hex($binary);
	// The sentinal we are looking for 'dash'.
	$pos=strpos($hex,'120464617368');
	// 14 bytes for the sentinel, + one more byte (two nibbles) for the normalised name itself.
	$hexEncodedName=substr($hex,$pos+14+2);
	$name=hex2bin($hexEncodedName);
	return $name;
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

// Create a keyed array where key is normalised name and value is the expiry date of the contested resource.
function getVotingEndDates():array{
	$timems=0;
	$namesAndDates=array();
	do{
		$count=0;
		$res = terminal("./.contestedResources.sh getVotingEndDates ".$timems);
		if($res['status']!=0)break;
		$json=(json_decode($res['output'],true));
		if(!isset($json))break;
		foreach($json as $arr){
			$name=getNameFromBase64($arr['serializedVotePolls'][0]);
			$timems=(int)$arr['timestamp'];
			$namesAndDates[$name]=$timems;
			$count++;
		}
	}while($count===100);
	return $namesAndDates;
}

$endDates=getVotingEndDates();
$mergedArr=array();
foreach($endDates as $name=>$dateInt){
	$length=sprintf('%02x', strlen((string)$name));
	$b64Name=base64_encode(hex2bin('12'.$length.bin2hex((string)$name)));
	$mergedArr[$name]=array("timestamp"=>$dateInt,"b64EncodedName"=>$b64Name);
}
// Merged array will now be sorted by voting timestamp.
// $mergedArr[normalised_name] returns array(["timestamp"]=>int, ["b64EncodedName"]=> string)
asort($mergedArr);
//echo '<pre>';var_dump($mergedArr);echo '</pre>';die;


/*
 * Returns an array or null.
 * ['name'] string 'nice name for title'
 * ['b64EncodedName'] string 'the name that these votes belong to'
 * ['abstainVoteTally'] int 'number of votes to abstain'
 * ['lockVoteTally'] int 'the number of votes to withhold the username'
 * ['contenders'] array 'null if none, otherwise list of contenders and their vote tally'
 * ['contenders']['contenderName'](voteTally=>int,votes=>array of identities)
 * ['allForVotesTally'] int 'The sum of all the contenders votes'
 * ['votingEndDate'] int 'The end date of the voting.'
 */
function fetchVotes(string $for, array& $mergedArr):?array{
	$data=array();
	foreach ($mergedArr as $key => $arr) {
		if ($arr["b64EncodedName"] == $for) {
			$votingEndDate = $arr["timestamp"];
			$normalised = (string)$key;
			break;
		}
	}
	// In case the user enters some bullshit in the GET string, we won't have a match, so return null.
	if(!isset($votingEndDate))return null;
	$data['votingEndDate']=(int)($votingEndDate/1000);
	$res = terminal("./.contestedResources.sh fetchVotes ".$for);
	if($res['status']!=0)return null;
	// Returns array(3)  ["contenders"] which is an array,  ["abstainVoteTally"] int, ["lockVoteTally"] int.
	$votesJson=(json_decode($res['output'],true));
	if(!isset($votesJson["contenders"]))return null;
	$data['abstainVoteTally']=$votesJson['abstainVoteTally'];
	$data['lockVoteTally']=$votesJson['lockVoteTally'];

	$voteTally=0;
	foreach($votesJson["contenders"] as $arr){
		$identifier=base58_encode(base64_decode($arr["identifier"]));
		$document=$arr['document'];
		if (!isset($data['name']))
			$data['name'] = htmlspecialchars(getNameFromDocument($document, $normalised));
		$voteCount=$arr['voteCount'];
		$voteTally+=$voteCount;

		$votesArr=array();
		if($voteCount>0){
			// Now to the list of voters for this contender on this resource.
			$res=terminal("./.contestedResources.sh getContestantVotes ".$for." ".$arr["identifier"]);
			if($res['status']==0)
				$votesArr=explode("\n", trim($res['output']));
		}
		if(!isset($data['contenders']))
			$data['contenders']=array();
		array_push($data['contenders'],array($identifier=>array('voteTally'=>$voteCount,'votes'=>$votesArr)));
	}
	$data['allForVotesTally']=$voteTally;
	$data['abstainVotes']=array();
	if($votesJson['abstainVoteTally']>0){
		$res=terminal("./.contestedResources.sh getAbstainVotes ".$for);
		if($res['status']==0)
			$data['abstainVotes']=explode("\n", trim($res['output']));
	}
	$data['lockVotes']=array();	
	if($votesJson['lockVoteTally']>0){
		$res=terminal("./.contestedResources.sh getLockVotes ".$for);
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
foreach($mergedArr as $key => $value){
	if(isset($_GET['fetch'])&&$_GET['fetch']===$value['b64EncodedName'])
		echo "\t\t\t<li><a class=\"selected\" href=\"?fetch=".$value['b64EncodedName']."\">".$key."</a></li>\n";
	else
		echo "\t\t\t<li><a href=\"?fetch=".$value['b64EncodedName']."\">".$key."</a></li>\n";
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
		echo "\t\t<p>";
		$oneWeek=60*60*24*8;	// I don't know why this calc works better.
		$timeRemaining=$fetchedVotesArr['votingEndDate']-$oneWeek-time();
		if($timeRemaining>0)
			echo "The ability to <a title=\"You can try to purchase this name also. The votes will decide who gets it.\" href=\"#\">contest this resource</a> ends in ".date('d',$timeRemaining)." days and ".date('H',$timeRemaining)." hours, ".date('i',$timeRemaining)." mins ".date('s',$timeRemaining)." seconds.";
		else
			echo "The time to contest this resource has passed.";
		echo "\t\t</p>\n";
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

