<?php
return new class extends \data\UpgradeLib {

	/*
	 * Couper sur une livraison un mode qui n'était pas le dernier écrivait ses modes en objet JSON (`{"1": 37}`) au lieu
	 * d'une liste (`[37]`), et `JSON_CONTAINS` n'y trouvait plus aucun mode : supprimer un mode encore cité par la
	 * livraison l'effaçait au lieu de le marquer supprimé. Les valeurs de l'objet redeviennent la liste, dans leur ordre.
	 */

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(
				\data\SchemaLib::hasColumn($base, 'shopDate', 'points') and
				(int)\shop\Date::model()->pdo()->select('SELECT COUNT(*) FROM '.$base.'.shopDate WHERE JSON_TYPE(points) = "OBJECT"')->fetchColumn() > 0
			) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'shopDate', 'points')) {
				\data\SchemaLib::exec('UPDATE '.$base.'.shopDate SET points = COALESCE(JSON_EXTRACT(points, "$.*"), JSON_ARRAY()) WHERE JSON_TYPE(points) = "OBJECT"');
			}

		}

	}

};
?>
