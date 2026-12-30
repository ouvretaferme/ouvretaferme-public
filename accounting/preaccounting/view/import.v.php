<?php
new AdaptativeView('/@/import/importer', function($data, StructureTemplate $t) {

	new \preaccounting\PreaccountingUi()->setImportMeta($t, $data->eStructure, new \preaccounting\ImportUi()->getHeader($data->eStructure, $data->month));

	echo new \preaccounting\ImportUi()->getContent($data->eStructure, $data->month, $data->sources, $data->count);

});

new AdaptativeView('all', function($data, PanelTemplate $t) {

	return new \preaccounting\ImportUi()->getAll($data->eStructure, $data->summary, $data->grid);

});
?>
