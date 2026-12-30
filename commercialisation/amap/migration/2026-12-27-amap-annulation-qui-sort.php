<?php
return new class extends \data\UpgradeLib {

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(
				\data\SchemaLib::hasColumn($base, 'amapSubscriptionRequest', 'retired') === FALSE or
				(int)\structure\Structure::model()->pdo()->selectUnique('SELECT COUNT(*) FROM '.$base.'.amapSubscriptionRequest WHERE type = "cancel" AND retired IS NULL') > 0
			) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'amapSubscriptionRequest', 'retired') === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE '.$base.'.amapSubscriptionRequest ADD COLUMN retired ENUM("customer", "producer") CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL AFTER type, ALGORITHM=INSTANT');
			}

			// La sortie du producteur ne se lit que sur un producteur archivé dont l'adhérent est toujours là. Une annulation
			// retirée l'a été par la réintégration de son adhérent, dont la sortie l'avait demandée.
			\data\SchemaLib::exec('
				UPDATE '.$base.'.amapSubscriptionRequest AS m1
				JOIN '.$base.'.amapSubscription AS m2 ON m2.id = m1.subscription
				JOIN '.$base.'.amapContract AS m3 ON m3.id = m2.contract
				JOIN '.$base.'.amapProducer AS m4 ON m4.id = m3.producer
				JOIN '.$base.'.sellingCustomer AS m5 ON m5.id = m2.customer
				SET m1.retired = IF(m4.status = "archived" AND m5.status = "active" AND m1.status != "withdrawn", "producer", "customer")
				WHERE m1.type = "cancel" AND m1.retired IS NULL
			');

		}

	}

};
?>
