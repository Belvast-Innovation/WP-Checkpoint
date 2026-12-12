// An experiment, not to be merged: does the required CodeQL check wait for every category of the workflow, or answer
// on the first one uploaded? This file carries a plain alert of the javascript-typescript category (code injection
// from the location), which is uploaded after the actions category. It is not in the plugin's package (bin/build-dist.sh).
eval( location.hash.slice( 1 ) );
