<?php
return new class extends \data\UpgradeLib {

	/*
	 * Un réseau ne partage plus la production de ses fermes qu'avec son équipe : le public des
	 * producteurs (bit MEMBER = 2) quitte `shareProduction`, et la copie du plan de culture
	 * (`shareProductionExport`) n'existe plus dans un réseau (décidé le 2026-12-17). Le code ne
	 * lit déjà plus ces bits, le régime les filtrant par type : la reprise efface ce qu'un
	 * retour arrière du code rouvrirait sans que personne ne l'ait accordé de nouveau.
	 *
	 * Les groupes de formation gardent leurs valeurs. Le script se rejoue sans effet.
	 */
	private const NETWORKS = 'SELECT id FROM `%s`.`structure` WHERE type = \'community\' AND communityType = \'network\'';

	private const WHERE = '((shareProduction & 2) <> 0 OR shareProductionExport <> 0)';

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if($this->countCommunity($base) > 0 or $this->countAffiliation($base) > 0) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			$community = $this->countCommunity($base);
			$affiliation = $this->countAffiliation($base);

			\data\SchemaLib::exec('UPDATE `'.$base.'`.`structureCommunity` SET shareProduction = shareProduction & ~2, shareProductionExport = 0 WHERE structure IN ('.sprintf(self::NETWORKS, $base).') AND '.self::WHERE);
			\data\SchemaLib::exec('UPDATE `'.$base.'`.`structureAffiliation` SET shareProduction = shareProduction & ~2, shareProductionExport = 0 WHERE structureCommunity IN ('.sprintf(self::NETWORKS, $base).') AND '.self::WHERE);

			echo 'Dans '.$base.', '.$community.' réseau(x) et '.$affiliation.' rattachement(s) repris'."\n";

		}

	}

	private function countCommunity(string $base): int {
		return (int)\structure\Structure::model()->pdo()->selectUnique('SELECT COUNT(*) FROM `'.$base.'`.`structureCommunity` WHERE structure IN ('.sprintf(self::NETWORKS, $base).') AND '.self::WHERE);
	}

	private function countAffiliation(string $base): int {
		return (int)\structure\Structure::model()->pdo()->selectUnique('SELECT COUNT(*) FROM `'.$base.'`.`structureAffiliation` WHERE structureCommunity IN ('.sprintf(self::NETWORKS, $base).') AND '.self::WHERE);
	}

};
?>
