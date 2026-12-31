#!/bin/bash
#set -x

#ip=66.245.196.52
#ip=157.173.202.14
ip=$(</var/www/html/evonodes/.good_evonode_ip.txt)
[[ "$ip" == "" ]] && ip=157.173.202.14

listContestedResources(){
	json=$(grpcurl -import-path /var/www/dash.vote -d @ -proto .platform.proto "$ip:443" org.dash.platform.dapi.v0.Platform.getContestedResources <<< '{"v0":{"prove": false,"contract_id":"5mjGWa9mruHnLBht3ntbfgodcSoJxA1XIfYiv1PFMVU=","document_type_name":"domain","index_name":"parentNameAndLabel","start_index_values":["EgRkYXNo"]}}')
	jq -r '.v0.contestedResourceValues.contestedResourceValues[]' <<< $json
}

# Prints the part of a request that names a contest. Takes the contract ID (base64), the
# document type, the index, and then each index value (base64). For a username:
# 5mjGWa9mruHnLBht3ntbfgodcSoJxA1XIfYiv1PFMVU= domain parentNameAndLabel EgRkYXNo <name>
pollFields(){
	(($#<4))&&return 1
	jq -cn --arg contract "$1" --arg type "$2" --arg index "$3" '{contract_id:$contract,document_type_name:$type,index_name:$index,index_values:$ARGS.positional}' --args "${@:4}"
}

# Takes a contest, as pollFields does.
fetchVotes(){
	local poll
	poll=$(pollFields "$@")||return 1
	json=$(jq -c '{v0:(.+{prove:false,result_type:2,allow_include_locked_and_abstaining_vote_tally:true})}' <<< "$poll"|grpcurl -import-path /var/www/dash.vote -d @ -proto .platform.proto "$ip:443" org.dash.platform.dapi.v0.Platform.getContestedResourceVoteState|jq .v0.contestedResourceContenders)
	echo "$json"
}

# Takes one argument which is the base64 encoded document.
# Prints the ascii non-normalised name.
getName(){
	local document
	local hex
	local len
	local name
	document="$1"
	[[ -z "$document" ]]&&return 1
	hex=$(base64 -d <<< "$document"|hexdump -ve '/1 "%02x"')
	len=${hex:186:2}
	# Convert to decimal
	len=$((16#$len))
	# Multiply by 2, because in HEX each char is just a nibble.
	len=$((len*=2))
	name=${hex:188:$len}
	# Convert hex to ASCII.
	xxd -r -p <<<$name
}

# Takes one parameter the Unix time in millis.
getVotingEndDates(){
	local timems
	timems="${1:-0}"
	grpcurl -import-path /var/www/dash.vote -d @ -proto .platform.proto "$ip:443" org.dash.platform.dapi.v0.Platform.getVotePollsByEndDate<<< "{\"v0\":{\"prove\":false,\"ascending\":true,\"start_time_info\":{\"start_time_included\":true,\"start_time_ms\":$timems}}}"|jq -r '.v0.votePollsByTimestamps.votePollsByTimestamps'
}

# Return just a list of voter IDs, not a json.
# Takes the contestant ID (base64) and then a contest, as pollFields does.
getContestantVotes(){
	local contestantIdB64
	local poll
	contestantIdB64="$1"
	(($#<5))&&return 1
	shift
	poll=$(pollFields "$@")||return 1
	jq -c --arg id "$contestantIdB64" '{v0:(.+{prove:false,contestant_id:$id})}' <<< "$poll"|grpcurl -import-path /var/www/dash.vote -d @ -proto .platform.proto "$ip:443" org.dash.platform.dapi.v0.Platform.getContestedResourceVotersForIdentity|jq -r '.v0.contestedResourceVoters.voters.[]'
}


# Takes a contest, as pollFields does.
getAbstainVotes(){
	getContestantVotes "AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAE=" "$@"
}

# Takes a contest, as pollFields does.
getLockVotes(){
	getContestantVotes "AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAI=" "$@"
}

"$@" 2>>".${0}_error.log"

