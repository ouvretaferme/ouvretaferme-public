<?php
return new class extends \data\UpgradeLib {

	/*
	 * L'échéance d'un abonnement réglé en une fois, due à sa première livraison (`\pass\PaymentLib::build()`), pour ceux que
	 * le code d'avant a souscrits sans échéance, dans les structures où les abonnements sont ouverts
	 * (`\pass\PassSetting::$structures`).
	 *
	 * Un abonnement à la demande sans livraison datée n'en reçoit pas, comme à la souscription. Un abonnement résilié n'en
	 * reçoit une que s'il a été réglé, ou s'il doit encore quelque chose sur sa facture : la résiliation retire l'échéance
	 * de celui qui ne doit rien et n'a rien payé.
	 */
	private const COLUMNS = [
		'pass' => ['id', 'structure', 'offer', 'sale', 'status', 'payments', 'price'],
		'passOffer' => ['id', 'paymentMode'],
		'passDelivery' => ['pass', 'status', 'date'],
		'passPayment' => ['pass', 'structure', 'position', 'dueAt', 'amount'],
		'sellingSale' => ['id', 'invoice', 'pass', 'duplicateOf', 'priceIncludingVat'],
		'payment' => ['sale', 'structure', 'status'],
	];

	public function check(): bool {

		foreach($this->getBases() as $base) {

			$query = $this->getMissing($base);

			if(
				$query !== NULL and
				(int)\structure\Structure::model()->pdo()->selectUnique('SELECT COUNT(*) FROM ('.$query.') missing') > 0
			) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			$query = $this->getMissing($base);

			if($query === NULL) {
				continue;
			}

			$table = '`'.$base.'`.`passPayment`';

			// Un geste fait pendant la reprise a pu créer l'échéance entre la lecture et l'écriture : la sienne reste
			\data\SchemaLib::exec('
				INSERT INTO '.$table.' (`pass`, `structure`, `position`, `dueAt`, `amount`)
				SELECT missing.`passId`, missing.`passStructure`, 1, missing.`firstAt`, missing.`passPrice` FROM ('.$query.') missing
				ON DUPLICATE KEY UPDATE '.$table.'.`pass` = '.$table.'.`pass`
			');

		}

	}

	/** Les abonnements sans leur échéance, avec sa date et son montant. NULL quand il n'y a rien à reprendre sur cette base. */
	private function getMissing(string $base): ?string {

		$structures = \pass\PassSetting::$structures;

		if($structures === []) {
			return NULL;
		}

		$inStructures = ($structures === NULL) ? '' : 'p.`structure` IN ('.implode(', ', array_map(intval(...), $structures)).') AND';

		// Un script plus récent peut retirer une de ces colonnes : sans elle, il n'y a plus rien à reprendre
		foreach(self::COLUMNS as $table => $columns) {
			foreach($columns as $column) {
				if(\data\SchemaLib::hasColumn($base, $table, $column) === FALSE) {
					return NULL;
				}
			}
		}

		return '
			SELECT
				p.`id` AS passId, p.`structure` AS passStructure, p.`price` AS passPrice,
				COALESCE(MIN(IF(d.`status` = \'canceled\', NULL, d.`date`)), MIN(d.`date`)) AS firstAt
			FROM `'.$base.'`.`pass` p
			JOIN `'.$base.'`.`passOffer` o ON o.`id` = p.`offer` AND o.`paymentMode` = \'subscription\'
			JOIN `'.$base.'`.`sellingSale` s ON s.`id` = p.`sale`
			JOIN `'.$base.'`.`passDelivery` d ON d.`pass` = p.`id` AND d.`date` IS NOT NULL
			WHERE '.$inStructures.'
				p.`payments` = 1 AND p.`price` > 0
				AND NOT EXISTS (SELECT 1 FROM `'.$base.'`.`passPayment` e WHERE e.`pass` = p.`id`)
				AND (
					p.`status` != \'canceled\'
					OR EXISTS (SELECT 1 FROM `'.$base.'`.`payment` y WHERE y.`sale` = p.`sale` AND y.`structure` = p.`structure` AND y.`status` = \'paid\')
					OR (
						s.`invoice` IS NOT NULL
						AND p.`price` + COALESCE((
							SELECT SUM(c.`priceIncludingVat`) FROM `'.$base.'`.`sellingSale` c
							WHERE c.`pass` = p.`id` AND c.`duplicateOf` = p.`sale` AND c.`priceIncludingVat` < 0
						), 0) > 0
					)
				)
			GROUP BY p.`id`, p.`structure`, p.`price`
		';

	}

};
?>
