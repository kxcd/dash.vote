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

fetchVotes(){
	local for
	for="$1"
	[[ -z "$for" ]]&&return 1
	json=$(grpcurl -import-path /var/www/dash.vote -d @ -proto .platform.proto "$ip:443" org.dash.platform.dapi.v0.Platform.getContestedResourceVoteState<<< "{\"v0\":{\"prove\": false,\"contract_id\":\"5mjGWa9mruHnLBht3ntbfgodcSoJxA1XIfYiv1PFMVU=\",\"document_type_name\":\"domain\",\"index_name\":\"parentNameAndLabel\",\"index_values\":[\"EgRkYXNo\",\"$for\"],\"result_type\":2,\"allow_include_locked_and_abstaining_vote_tally\":true}}"|jq .v0.contestedResourceContenders)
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
getContestantVotes(){
	local resourceNameB64
	local contestantIdB64
	resourceNameB64="$1"
	contestantIdB64="$2"
	(($#<2))&&return 1
	grpcurl -import-path /var/www/dash.vote -d @ -proto .platform.proto "$ip:443" org.dash.platform.dapi.v0.Platform.getContestedResourceVotersForIdentity <<< "{\"v0\":{\"prove\": false,\"contract_id\":\"5mjGWa9mruHnLBht3ntbfgodcSoJxA1XIfYiv1PFMVU=\",\"document_type_name\":\"domain\",\"index_name\":\"parentNameAndLabel\",\"index_values\":[\"EgRkYXNo\",\"$resourceNameB64\"],\"contestant_id\":\"$contestantIdB64\"}}"|jq -r '.v0.contestedResourceVoters.voters.[]'
}


getAbstainVotes(){
	local resourceNameB64
	resourceNameB64="$1"
	[[ -z "$resourceNameB64" ]] && return 1
	getContestantVotes "$resourceNameB64" "AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAE="
}

getLockVotes(){
	local resourceNameB64
	resourceNameB64="$1"
	[[ -z "$resourceNameB64" ]] && return 1
	getContestantVotes "$resourceNameB64" "AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAI="
}

"$@" 2>>".${0}_error.log"

