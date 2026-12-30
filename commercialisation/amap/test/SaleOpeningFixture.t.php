<?php
namespace amap;

/**
 * Deux producteurs d'une AMAP sans boutique en ligne sur trois jeudis qui se suivent, le premier avec ses ventes nées,
 * les deux autres à servir le même jour par un délai de dix jours. L'AMAP apprend la fin des commandes la veille.
 *
 * Ce décor est validé hors de la transaction des tests : il sert aux passes des ventes qui échouent (`SaleOpening`,
 * `SaleError`).
 */
abstract class SaleOpeningFixtureTest extends SubscriptionFixtureTest {

	const NAME_AMAP_OPENING = 'zzTest AMAP des ouvertures';
	const NAME_PRODUCERS_OPENING = ['zzTest Ferme des ouvertures', 'zzTest Ferme des ouvertures 2'];
	const EMAIL_OPENING = 'zztest.ouvertures@example.org';

	const DATES = 3;

	protected \Collection $cProducerOpening;
	protected \Collection $cDistributionOpening;
	protected ?string $openingFailure = NULL;

	public function init(): void {

		parent::init();

		$eUserOnline = \user\ConnectionLib::getOnline();

		try {
			\structure\StructureLib::keepConnection(fn() => $this->seedOpening());
		} catch(\Throwable $e) {
			$this->openingFailure = $e->getMessage().' ('.$e->getFile().':'.$e->getLine().')';
		}

		$this->forgetSeed();

		\user\ConnectionLib::setOnline($eUserOnline);

	}

	protected function assertOpening(): bool {

		if($this->openingFailure !== NULL) {
			$this->assertFail('semis des ouvertures refusé : '.$this->openingFailure);
			return FALSE;
		}

		return TRUE;

	}

	protected function structures(): \Collection {
		return $this->cProducerOpening->getColumnCollection('producer');
	}

	protected function warningsOf(\Closure $pass): array {

		$warnings = [];

		set_error_handler(function(int $code, string $error) use(&$warnings) {
			$warnings[] = $error;
			return TRUE;
		});

		try {
			$pass();
		} finally {
			restore_error_handler();
		}

		return $warnings;

	}

	/** La tâche horaire sur ces dates, sans membre connecté. */
	protected function create(\Collection $cDistribution): void {

		$eUserOnline = \user\ConnectionLib::getOnline();

		\user\ConnectionLib::setOnline(new \user\User());

		try {
			SaleLib::createDueByDistributions($cDistribution);
		} finally {
			\user\ConnectionLib::setOnline($eUserOnline);
		}

	}

	protected function deliver(): void {
		SaleLib::deliverDueByAmap($this->cProducerOpening->first()['amap']);
	}

	/** Les deux dates sans vente, relues à chaque cas. */
	protected function datesToServe(): \Collection {

		$cDistribution = new \Collection();

		foreach([1, 2] as $position) {
			$eDistribution = DistributionLib::getById($this->nth($this->cDistributionOpening, $position)['id']);
			$cDistribution[$eDistribution['id']] = $eDistribution;
		}

		return $cDistribution;

	}

	protected function salesOf(Distribution $eDistribution): \Collection {

		return \selling\Sale::model()
			->select(['id', 'structure', 'preparationStatus'])
			->whereStructure('IN', $this->structures())
			->whereShopDate($eDistribution['shopDate'])
			->getCollection();

	}

	protected function statusesOf(Distribution $eDistribution): array {
		return $this->salesOf($eDistribution)->getColumn('preparationStatus');
	}

	protected function countProducersAnnounced(Distribution $eDistribution): int {

		return DistributionHolder::model()
			->whereDistribution($eDistribution)
			->whereProducer('IN', $this->cProducerOpening)
			->whereOrderEndEmailedAt('!=', NULL)
			->count();

	}

	protected function isAmapAnnounced(Distribution $eDistribution): bool {

		return \shop\Date::model()
			->whereId($eDistribution['shopDate'])
			->whereOrderEndEmailedAt('!=', NULL)
			->exists();

	}

	protected function shift(Distribution $eDistribution, int $days): string {
		return new \DateTimeImmutable($this->getDeliveryDate($eDistribution))->modify($days.' days')->format('Y-m-d');
	}

	private function seedOpening(): void {

		$eUser = $this->seedUser(self::EMAIL_OPENING, 'Ouvertures');

		$eStructureAmap = $this->seedStructure(\structure\Structure::AMAP, self::NAME_AMAP_OPENING, $eUser);

		$this->cProducerOpening = new \Collection();

		$pick = fn(array $thursdays) => array_slice($thursdays, -self::DATES);

		foreach(self::NAME_PRODUCERS_OPENING as $name) {

			$eStructureProducer = $this->seedStructure(\structure\Structure::PRODUCER, $name, $eUser);

			// Un lancement tué pendant `belowFloor()` laisse la structure sous le plancher, où plus rien ne l'ouvre.
			\structure\Structure::model()
				->whereId($eStructureProducer)
				->whereVersion('<', \data\MigrateLib::FLOOR * 10)
				->update(['version' => \data\MigrateLib::FLOOR * 10]);

			[$eProducer, $cDistribution] = $this->seedEngaged($eUser, $eStructureAmap, $eStructureProducer, $pick, ['saleDelay' => 10]);

			$this->cProducerOpening[$eProducer['id']] = $eProducer;

			if($this->cProducerOpening->count() === 1) {

				$this->cDistributionOpening = $cDistribution->slice($cDistribution->count() - self::DATES, self::DATES);

				// Le producteur suivant tient les mêmes jeudis.
				$dates = $this->cDistributionOpening->makeArray(fn(Distribution $eDistribution) => $this->getDeliveryDate($eDistribution));
				$pick = fn() => $dates;

			}

		}

		$this->restoreOpening();

		$eDistributionFirst = $this->nth($this->cDistributionOpening, 0);

		foreach($this->cProducerOpening as $eProducer) {

			$served = \selling\Sale::model()
				->whereStructure($eProducer['producer'])
				->whereShopDate($eDistributionFirst['shopDate'])
				->exists();

			if($served === FALSE) {
				$this->inStructure($eProducer['producer'], fn() => SaleLib::createByDistribution($eProducer, DistributionLib::getById($eDistributionFirst['id'])));
			}

		}

	}

	/**
	 * Une passe fautive valide ce qu'elle écrit pendant l'échec : les ventes livrées et les fins de commandes annoncées
	 * reviennent à leur départ, sans quoi un défaut corrigé laisserait le test rouge.
	 */
	private function restoreOpening(): void {

		\selling\Sale::model()
			->whereStructure('IN', $this->structures())
			->whereShopDate('IN', $this->cDistributionOpening->getColumnCollection('shopDate'))
			->wherePreparationStatus(\selling\Sale::DELIVERED)
			->update(['preparationStatus' => \selling\Sale::CONFIRMED]);

		DistributionHolder::model()
			->whereDistribution('IN', $this->cDistributionOpening)
			->whereProducer('IN', $this->cProducerOpening)
			->update(['orderEndEmailedAt' => NULL]);

		\shop\Date::model()
			->whereId('IN', $this->cDistributionOpening->getColumnCollection('shopDate'))
			->update(['orderEndEmailedAt' => NULL]);

	}

}
?>
