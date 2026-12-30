<?php
namespace structure;

class QueueObserverLib {

	/**
	 * La file sert ses tâches par lots (`QueueLib::BATCH`) dans un même passage : un réglage, un exercice ou un mode de
	 * règlement que l'utilisateur change pendant l'une est lu par la suivante. Entre deux passages, `PageLib::common()`
	 * joue le même oubli.
	 */
	public static function taskStarted(\queue\Task $eTask): void {
		ConfigurationLib::forgetEverywhere();
	}

}
?>
