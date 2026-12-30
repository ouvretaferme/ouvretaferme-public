<?php
namespace invoicing;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/UploadedFileFixture.php';

/**
 * Le complément d'une facture qui échoue à l'enregistrement ne laisse pas sa pièce jointe sur le disque.
 * `EventLib::storeAttachment()` l'écrit avant la ligne de l'événement qui la cite, et l'annulation retire les lignes sans
 * toucher au disque : `InvoicingLib::addEvent()` retire donc le fichier après elle, par `InvoicingEventLib::deleteUnsaved()`.
 * Aucune purge ne le rattraperait, `CleanLib` ne voyant que les lignes `media`.
 *
 * La page `doAddEvent` est rejouée comme une requête, sur une plateforme que le test déclare : aucun appel à Super PDP.
 *
 * Lancement : dev/test package=invoicing file=UnsavedFile
 */
class UnsavedFileTest extends \account\AccountingTest {

	use \structure\PageReplayFixture;

	const STRUCTURE = \structure\FixtureLib::F2;

	const EMAIL_ADMIN = 'decor.f2.admin@example.org';

	/** La connexion de la plateforme du cas : les factures de ce partenaire sont les siennes. */
	const PARTNER = 990000001;

	const CONTENT = "%PDF-1.4\n% justificatif du cas\n%%EOF";

	const WRITE_FAILED = 'Écriture refusée (test)';

	/** Les pièces jointes que la plateforme du cas a reçues, dans l'ordre. */
	private array $sent = [];

	/** Le fichier posté, admis comme arrivé par un envoi le temps de la méthode. */
	private string $uploaded;

	public function setUp(): void {

		parent::setUp();

		\proof\StoredFileTest::record();

		$this->setPlatform();

		$this->uploaded = tempnam(sys_get_temp_dir(), 'unsaved-');
		file_put_contents($this->uploaded, self::CONTENT);
		UploadedFileFixture::admit($this->uploaded);

		$_FILES = ['attachment' => ['name' => 'justificatif.pdf', 'type' => 'application/pdf', 'tmp_name' => $this->uploaded, 'error' => UPLOAD_ERR_OK, 'size' => strlen(self::CONTENT)]];

	}

	public function tearDown(): void {

		new \ReflectionProperty(PlatformLib::class, 'platform')->setValue(NULL, NULL);
		$this->setModel(NULL);

		unlink($this->uploaded);
		UploadedFileFixture::forget();
		$_FILES = [];

		parent::tearDown();

		\proof\StoredFileTest::clear();

	}

	/** La base refuse l'événement, sa pièce jointe déjà écrite. Le même envoi part une fois la cause retirée. */
	public function testAFailedEventLeavesNoFile(): void {

		$eInvoicing = $this->createSuspended();

		// Une colonne obligatoire vidée au moment d'écrire : le refus est celui de MySQL, dans la transaction du produit
		$mOutgoingEvent = new class extends OutgoingEventModel {

			public ?string $hash = NULL;
			public array $files = [];

			public function insert(&$value): int {

				$this->hash = $value['attachmentHash'];
				$this->files = \proof\StoredFileTest::getLeft();

				$value['invoicingPartnerId'] = NULL;

				return parent::insert($value);

			}

		};

		$this->setModel($mOutgoingEvent);

		$thrown = $this->complete($eInvoicing);

		$this->assertTrue($thrown instanceof \ModuleException and str_contains($thrown->getMessage(), 'invoicingPartnerId'), 'l\'erreur de la base remonte, '.$this->describeThrown($thrown));
		$this->assertEquals([$mOutgoingEvent->hash], $this->getHashes($mOutgoingEvent->files), 'décor : la pièce jointe était sur le disque au moment du refus');

		$this->assertNothingLeft($eInvoicing, (string)$mOutgoingEvent->hash);

		$this->setModel(NULL);

		$thrown = $this->complete($eInvoicing);

		$this->assertTrue($thrown instanceof \ReloadAction, 'le même envoi part une fois la cause retirée, '.$this->describeThrown($thrown));
		$this->assertEquals(1, count(\proof\StoredFileTest::getLeft()), 'avec sa pièce jointe');

	}

	/** Le disque refuse la pièce jointe, sa ligne `media` déjà écrite : la ligne part avec l'annulation. */
	public function testAFailedWriteLeavesNoMedia(): void {

		$eInvoicing = $this->createSuspended();

		$driver = new class extends \storage\DriverLib {

			public static string $path = '';

			public static function sendBinary(string $data, string $path): void {
				self::$path = $path;
				throw new \Exception(UnsavedFileTest::WRITE_FAILED);
			}

		};

		\media\MediaSetting::$mediaDriver = $driver;

		$thrown = $this->complete($eInvoicing);

		$this->assertEquals(self::WRITE_FAILED, $thrown->getMessage(), 'l\'erreur du disque remonte');
		$this->assertTrue($driver::$path !== '', 'décor : l\'écriture a été demandée');

		$this->assertNothingLeft($eInvoicing, pathinfo($driver::$path, PATHINFO_FILENAME));

	}

	/** Sans pièce jointe, le statut part aussi d'un geste qui a sa propre transaction : son erreur n'annule pas ce qu'il a écrit. */
	public function testAFailedEventWithoutFileKeepsTheCallerTransaction(): void {

		$eInvoicing = InvoicingLib::getById($this->createSuspended()['id']);

		$this->setModel(new class extends OutgoingEventModel {

			public function insert(&$value): int {
				throw new \Exception(UnsavedFileTest::WRITE_FAILED);
			}

		});

		Invoicing::model()->beginTransaction();

		Invoicing::model()->update($eInvoicing, ['number' => 'UF-CALLER']);

		$message = NULL;

		try {
			InvoicingLib::addEvent($eInvoicing, InvoicingSetting::STATUS_COMPLETED);
		} catch(\Throwable $exception) {
			$message = $exception->getMessage();
		}

		$this->assertEquals(self::WRITE_FAILED, $message, 'l\'erreur remonte à l\'appelant');
		$this->assertTrue(Invoicing::model()->inCallerTransaction(), 'sa transaction est toujours ouverte');
		$this->assertEquals('UF-CALLER', InvoicingLib::getById($eInvoicing['id'])['number'], 'ce qu\'il a écrit est gardé');

		Invoicing::model()->rollBack();

	}

	/** Témoin : un complément enregistré garde sa pièce jointe, celle que l'événement cite et que la plateforme reçoit. */
	public function testASavedEventKeepsItsFile(): void {

		$eInvoicing = $this->createSuspended();

		$thrown = $this->complete($eInvoicing);

		$this->assertTrue($thrown instanceof \ReloadAction, 'le complément part, '.$this->describeThrown($thrown));

		$files = \proof\StoredFileTest::getLeft();

		$this->assertEquals([self::CONTENT], array_map(file_get_contents(...), $files), 'le fichier déposé est sur le disque');
		$this->assertEquals($this->getHashes($files), $this->getAttachmentHashes($eInvoicing), 'l\'événement le cite');
		$this->assertEquals($this->getHashes($files), $this->sent, 'la plateforme le reçoit');
		$this->assertEquals([TRUE], array_map($this->hasMedia(...), $this->getHashes($files)), 'sa ligne media est enregistrée');
		$this->assertFalse(Invoicing::model()->inCallerTransaction(), 'aucune transaction ne reste ouverte');

	}

	/** Rien ne reste d'un complément qui a échoué. */
	private function assertNothingLeft(Invoicing $eInvoicing, string $hash): void {

		$this->assertEquals([], \proof\StoredFileTest::getLeft(), 'aucun fichier ne reste sur le disque');
		$this->assertFalse($this->hasMedia($hash), 'aucune ligne media');
		$this->assertFalse(Invoicing::model()->inCallerTransaction(), 'aucune transaction ne reste ouverte');
		$this->assertEquals(0, OutgoingEvent::model()->whereInvoicing($eInvoicing)->count(), 'aucun événement n\'est en file');
		$this->assertEquals([], $this->sent, 'rien ne part chez la plateforme');

	}

	private function complete(Invoicing $eInvoicing): \Throwable {

		return $this->replayPage('invoicing/invoicing', 'doAddEvent', 'POST', \user\UserLib::getByEmail(self::EMAIL_ADMIN), [
			'structure' => (string)$this->eStructure['id'],
			'id' => (string)$eInvoicing['id'],
			'statusCode' => InvoicingSetting::STATUS_COMPLETED,
		]);

	}

	private function hasMedia(string $hash): bool {

		return \media\Media::model()
			->whereType('invoicing-event')
			->whereHash($hash)
			->exists();

	}

	/** Les hashs des fichiers, que leur nom porte. */
	private function getHashes(array $files): array {
		return array_map(fn(string $file) => pathinfo($file, PATHINFO_FILENAME), $files);
	}

	private function getAttachmentHashes(Invoicing $eInvoicing): array {

		return OutgoingEvent::model()
			->whereInvoicing($eInvoicing)
			->getColumn('attachmentHash');

	}

	/** Le modèle par lequel les événements s'enregistrent, NULL pour celui du produit. */
	private function setModel(?OutgoingEventModel $mOutgoingEvent): void {
		new \ReflectionProperty(OutgoingEventElement::class, 'model')->setValue(NULL, $mOutgoingEvent);
	}

	/** Une plateforme connectée qui accepte tout statut. Toute opération que le complément n'emploie pas lève. */
	private function setPlatform(): void {

		$this->sent = [];

		$operations = [];

		foreach(PlatformLib::OPERATIONS as $operation) {
			$operations[$operation] = fn() => throw new \LogicException('le cas n\'appelle pas la plateforme agréée : '.$operation);
		}

		$operations['getValidPartner'] = fn(): int => self::PARTNER;
		$operations['isConnectedPartner'] = fn(int $partner): bool => ($partner === self::PARTNER);
		$operations['getSynchronization'] = fn(): array => ['status' => PlatformLib::DONE, 'at' => \Clock::datetime()];
		$operations['sendEvent'] = function(int $partnerId, string $status, array $options, ?string $attachmentHash, ?string $attachmentFilename): array {
			$this->sent[] = $attachmentHash;
			return ['id' => random_int(990000000, 999999999), 'httpCode' => 200, 'message' => NULL];
		};
		$operations['afterSendEvent'] = fn() => NULL;
		$operations['synchronizeWithoutFail'] = fn() => NULL;
		$operations['forget'] = fn() => NULL;

		new \ReflectionProperty(PlatformLib::class, 'platform')->setValue(NULL, $operations);

	}

	/** Une facture émise que l'acheteur a suspendue, seul état qui admet un complément. */
	private function createSuspended(): Invoicing {

		$partnerId = random_int(990000000, 999999999);

		// Sans build() : une facture électronique est recopiée de la plateforme, jamais saisie
		$eInvoicing = new Invoicing([
			'partnerId' => $partnerId,
			'partner' => self::PARTNER,
			'direction' => Invoicing::OUT,
			'processingRule' => InvoicingSetting::PROCESSING_RULE_B2B,
			'profile' => Invoicing::FINAL,
			'number' => 'UF-'.$partnerId,
			'type' => 380,
			'date' => \Clock::date(),
			'status' => Invoicing::SYNCHRONIZED,
			'pdpStatus' => InvoicingSetting::STATUS_SUSPENDED,
			'invoice' => new \selling\Invoice(),
			'priceExcludingVat' => 100.0,
			'priceIncludingVat' => 120.0,
			'netPriceIncludingVat' => 120.0,
			'amountDueForPayment' => 120.0,
			'hasVat' => TRUE,
			'vat' => 20.0,
			'createdAt' => \Clock::datetime(),
		]);

		InvoicingLib::create($eInvoicing);

		return $eInvoicing;

	}

}
?>
