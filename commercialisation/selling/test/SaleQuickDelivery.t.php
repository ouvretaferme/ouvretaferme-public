<?php
namespace selling;

/**
 * La date de livraison et les frais de livraison d'une vente, modifiés au clic sur la page de la vente
 * (`selling/sale`, `quick` sur `deliveredAt` et `shipping`), se jugent sur la vente relue sous son verrou.
 *
 * La garde (`Sale::canUpdate()`, `Sale::isOpen()`) se jugeait sur la vente lue avant la transaction : une vente
 * livrée, annulée, facturée ou clôturée entre la lecture de la page et l'écriture recevait encore la nouvelle date
 * ou les nouveaux frais. La page relit la vente à chaque requête, la course se joue donc dans la seule requête
 * d'écriture : elle se juge à ce que la page envoie, une lecture verrouillée de la vente qui porte les colonnes de
 * la garde, avant l'écriture, lue dans les requêtes du geste (`\Database::capture()`).
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=selling file=SaleQuickDelivery
 */
class SaleQuickDeliveryTest extends \catalog\CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new SaleModel();
	}

	/**
	 * Joue `doQuick` de la vente, et rend ce qu'il lève avec les requêtes qu'il a envoyées.
	 *
	 * @return array{\Throwable, string[]}
	 */
	private function executeQuick(Sale $eSale, string $property, string $value): array {

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, 'POST');

		[$postInitial, $requestInitial] = [$_POST, $_REQUEST];
		$_POST = ['id' => (string)$eSale['id'], 'property' => $property, $property => $value];
		$_REQUEST = $_POST;

		$action = new \LogicException('doQuick n\'a rien levé');

		$level = ob_get_level();
		ob_start();

		try {
			$queries = \Database::capture(function() use(&$action) {
				try {
					\Page::execute(new \ReflectionMethod(\Page::class, 'getPages')->invoke(NULL, '@module/selling/Sale/doQuick'), new \stdClass());
				} catch(\Throwable $e) {
					$action = $e;
				}
			});
		} finally {
			while(ob_get_level() > $level) {
				ob_end_clean();
			}
			[$_POST, $_REQUEST] = [$postInitial, $requestInitial];
			$requestMethod->setValue(NULL, $requestMethodInitial);
		}

		return [$action, $queries];

	}

	/** Le rang de la lecture verrouillée de la vente qui porte `$column`, NULL s'il n'y en a pas. */
	private function findLockReading(array $queries, string $column): ?int {

		return $this->findQuery($queries, fn(string $query) => (
			$this->isLock($query, new SaleModel()) and
			str_contains($query, $column)
		));

	}

	/** Le rang de l'écriture de `$column` sur la vente, NULL s'il n'y en a pas. */
	private function findUpdate(array $queries, string $column): ?int {

		return $this->findQuery($queries, fn(string $query) => (
			str_starts_with(ltrim($query), 'UPDATE') and
			str_contains($query, 'sellingSale') and
			str_contains($query, $column)
		));

	}

	/**
	 * Sur une vente confirmée, la date et les frais s'écrivent, après une lecture verrouillée de la vente qui porte
	 * chaque colonne que juge la garde.
	 */
	public function testQuickLocksGuardBeforeWrite(): void {

		$eSale = $this->createSale(properties: ['preparationStatus' => Sale::CONFIRMED]);
		$this->createItem($eSale, $this->getProduct());

		$date = date('Y-m-d', \Clock::shift('NOW + 3 DAYS'));

		[$action, $queries] = $this->executeQuick($eSale, 'deliveredAt', $date);

		$this->assertEquals(\ReloadLayerAction::class, get_class($action), 'la date s\'écrit, levé : '.get_class($action).' '.$action->getMessage());
		$this->assertEquals($date, Sale::model()->whereId($eSale['id'])->getValue('deliveredAt'), 'la date est celle saisie');

		$update = $this->findUpdate($queries, 'deliveredAt');
		$this->assertDiffer(NULL, $update, 'la date s\'écrit sur la vente');

		foreach(['profile', 'preparationStatus', 'closed', 'invoice', 'deliveredAt'] as $column) {
			$lock = $this->findLockReading($queries, $column);
			$this->assertDiffer(NULL, $lock, 'la date rejuge « '.$column.' » sous le verrou de la vente');
			$this->assertTrue($lock !== NULL and $lock < $update, 'le verrou qui lit « '.$column.' » précède l\'écriture de la date');
		}

		[$action, $queries] = $this->executeQuick($eSale, 'shipping', '4.5');

		$this->assertEquals(\ReloadLayerAction::class, get_class($action), 'les frais s\'écrivent, levé : '.get_class($action).' '.$action->getMessage());
		$this->assertEquals(4.5, Sale::model()->whereId($eSale['id'])->getValue('shipping'), 'les frais sont ceux saisis');

		$update = $this->findUpdate($queries, 'shipping');
		$lock = $this->findLockReading($queries, 'preparationStatus');

		$this->assertDiffer(NULL, $lock, 'les frais rejugent la vente sous verrou');
		$this->assertTrue($lock !== NULL and $update !== NULL and $lock < $update, 'le verrou précède l\'écriture des frais');

	}

	/** Sur une vente livrée, ni la date ni les frais ne s'écrivent. */
	public function testDeliveredSaleRefused(): void {

		$date = \Clock::date();

		$eSale = $this->createSale(properties: ['preparationStatus' => Sale::DELIVERED, 'deliveredAt' => $date]);
		$this->createItem($eSale, $this->getProduct());

		[$action] = $this->executeQuick($eSale, 'deliveredAt', date('Y-m-d', \Clock::shift('NOW + 3 DAYS')));

		$this->assertTrue($action instanceof \Action and $action instanceof \ReloadLayerAction === FALSE, 'la date d\'une vente livrée est refusée, levé : '.get_class($action));
		$this->assertEquals($date, Sale::model()->whereId($eSale['id'])->getValue('deliveredAt'), 'la date reste');

		[$action] = $this->executeQuick($eSale, 'shipping', '4.5');

		$this->assertTrue($action instanceof \Action and $action instanceof \ReloadLayerAction === FALSE, 'les frais d\'une vente livrée sont refusés, levé : '.get_class($action));
		$this->assertEquals(NULL, Sale::model()->whereId($eSale['id'])->getValue('shipping'), 'aucun frais ne s\'écrit');

	}

}
?>
