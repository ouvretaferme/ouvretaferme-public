<?php
/**
 * Pose en dev ce que les modules (`.m.php`) déclarent et que les bases n'ont pas, sans attendre la migration : une
 * table neuve, une colonne, une valeur d'enum, dans la base commune et dans celle de chaque structure.
 * php framework/lime.php -e dev data/schema
 * php framework/lime.php -e dev data/schema write=1
 * php framework/lime.php -e dev data/schema package=note module=Note write=1
 * php framework/lime.php -e dev data/schema remove=note.archived,product.origin write=1
 *
 * Sans `write=1`, la commande dit ce qu'elle ferait et n'écrit rien. `package=` et `module=` bornent la lecture, et un
 * module nommé est reconstruit même quand rien ne lui manque : un type, un index, une nullabilité ou une valeur par
 * défaut changés, une valeur d'enum retirée, ne se voient pas à la lecture.
 *
 * Tout se lit dans les `.m.php`, qu'un `.yml` changé régénère d'abord. Pour un package des bases de structure, par
 * `dev/module package= module= flags=E`, puis cette commande. Pour un package de la base commune, `flags=EB` régénère et
 * pose du même geste, `flags=ET` pour une table neuve : `flags=E` seul y est refusé tant qu'une colonne neuve manque.
 *
 * Arrêtent tout avant la première écriture, chacun avec sa commande :
 * - dans une table à reconstruire, une colonne que son module ne déclare plus, ou dont le nouveau type arrondirait les
 *   valeurs. `remove=` l'accepte ; une colonne renommée se lit comme un retrait et un ajout. `remove=all` accepte toute
 *   perte et retire toute colonne en trop, pour une base jetable ;
 * - une colonne obligatoire sans valeur par défaut sur une table remplie ;
 * - une base de structure en retard de migration ;
 * - une table `backup_<table>`, laissée par une reconstruction interrompue.
 * Une colonne en trop ailleurs se dit et n'arrête rien : une migration poussée en deux temps a cette forme entre les deux.
 *
 * Code de sortie : 0 quand rien de ce que la commande lit ne manque, 1 sur un arrêt, un échec ou un module nommé qui
 * n'est posé nulle part, 2 quand la lecture à blanc laisse quelque chose à poser.
 */
new Page()
	->cli('index', function($data) {

		try {

			\data\SchemaInstallLib::assertEnvironment(LIME_ENV);

			$isWrite = (GET('write') === '1');

			// Comme `data/upgrade` : un changement de schéma attend les passes de tests en cours
			if($isWrite) {
				\dev\TestLockLib::take(\dev\TestLockLib::SCHEMA, 'data/schema');
			}

			$result = \data\SchemaInstallLib::play(
				\data\SchemaInstallLib::getBases(GET('package'), GET('module')),
				isWrite: $isWrite,
				isForced: GET('module') !== '',
				remove: array_values(array_filter(explode(',', GET('remove')))),
				bounds: implode(' ', array_filter([GET('package') === '' ? '' : 'package='.GET('package'), GET('module') === '' ? '' : 'module='.GET('module')]))
			);

		} catch(\Throwable $e) {

			$result = [
				'code' => \data\SchemaInstallLib::EXIT_FAILED,
				'lines' => [],
				'end' => \data\MigrationPlayLib::getEnd('ECHEC', preg_replace('/\s+/', ' ', trim($e->getMessage())))
			];

		}

		foreach([...$result['lines'], $result['end']] as $line) {
			echo $line."\n";
		}

		$action = new VoidAction();
		$action->setExitCode($result['code']);
		throw $action;

	});
?>
