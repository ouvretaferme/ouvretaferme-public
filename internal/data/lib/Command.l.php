<?php
namespace data;

/**
 * Les commandes qui jouent d'office quand aucun argument ne les borne : un nom mal tapé (`dri=1`) y passerait pour une
 * absence, et la commande jouerait tout.
 */
class CommandLib {

	/**
	 * Arrête la commande sur un argument inconnu, avant qu'elle lise ou joue quoi que ce soit.
	 *
	 * @param list<string> $arguments les arguments admis
	 * @param string $next la commande à taper ensuite
	 */
	public static function check(array $arguments, string $next): void {

		$unknown = array_diff(array_map(strval(...), array_keys($_GET)), $arguments);

		if($unknown === []) {
			return;
		}

		echo MigrationPlayLib::getEnd('ECHEC', 'rien n\'a été lancé, argument inconnu, '.implode(', ', $unknown).' (admis '.implode(', ', $arguments).')', $next)."\n";

		$action = new \VoidAction();
		$action->setExitCode(UpgradeLib::EXIT_FAILED);
		throw $action;

	}

}
?>
