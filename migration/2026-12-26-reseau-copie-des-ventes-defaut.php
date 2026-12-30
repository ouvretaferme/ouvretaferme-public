<?php
return new class extends \data\UpgradeLib {

	const TABLES = ['structureCommunity', 'structureAffiliation'];

	public function check(): bool {

		foreach($this->getBases() as $base) {

			foreach(self::TABLES as $table) {

				if($this->isMissingDefault($base, $table)) {
					return FALSE;
				}

			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			foreach(self::TABLES as $table) {

				if($this->isMissingDefault($base, $table)) {
					\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`'.$table.'` ALTER COLUMN `shareSellingDuplicate` SET DEFAULT 0, ALGORITHM=INSTANT');
				}

			}

		}

	}

	/** Une base qui n'a plus la colonne n'attend plus de défaut : le script se tient pour joué après son retrait. */
	private function isMissingDefault(string $base, string $table): bool {

		return (
			\data\SchemaLib::hasColumn($base, $table, 'shareSellingDuplicate') and
			\data\SchemaLib::getColumnDefault($base, $table, 'shareSellingDuplicate') === NULL
		);

	}

};
?>
