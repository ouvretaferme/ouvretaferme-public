<?php
return new class extends \data\UpgradeLib {

	/*
	 * L'événement d'historique d'un abonnement à la demande réglé en une fois, dont le règlement vient d'être demandé au
	 * client par e-mail (`\pass\PaymentLib::recordClaim()`). La passe de 8 heures le relit pour ne pas le demander deux
	 * fois. Rien n'est repris : les e-mails partis avant ce script n'ont pas de ligne. La liste des événements est gardée
	 * une heure en cache, vidée après l'insertion.
	 */
	private const FQN = 'pass-payment-requested';

	private const NAME = 'Règlement demandé au client';

	public function check(): bool {

		foreach($this->getBases() as $base) {
			if($this->hasEvent($base) === FALSE) {
				return FALSE;
			}
		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {
			if($this->hasEvent($base) === FALSE) {
				\data\SchemaLib::exec('INSERT INTO `'.$base.'`.sellingEvent (name, fqn, color) VALUES ("'.self::NAME.'", "'.self::FQN.'", "#aaaaaa")');
			}
		}

		\Cache::redis()->delete('event-all');

	}

	private function hasEvent(string $base): bool {
		return ((int)\structure\Structure::model()->pdo()->selectUnique('SELECT COUNT(*) FROM `'.$base.'`.sellingEvent WHERE fqn = "'.self::FQN.'"') > 0);
	}

};
?>
