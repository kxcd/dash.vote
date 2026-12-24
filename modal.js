// Get all the modals.
let arr = document.querySelectorAll('div.modal');

// When the user clicks anywhere outside of the modal, close it.
window.onclick = function(event){
	for(i=0;i<arr.length;i++)
		if(event.target == arr[i])
			arr[i].style.display='none';
}
