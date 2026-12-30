<?php
new HtmlView('attestation', function($data, AccountingPdfTemplate $t) {

	echo new \financialYear\FecUi()->getAttestation($data->eStructureIdentity);

});
