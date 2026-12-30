<?php
namespace invoicing;

/**
 * Qui donne chaque statut du référentiel, que la rangée « Facture électronique » écrit après « Par », que les
 * étapes du suivi écrivent sous chaque badge et que l'historique écrit dans sa phrase (`EventUi::getStatusRole()`). Sans base : la facture est construite
 * à la main, sans tiers, et la structure connectée ne porte que son nom.
 * Lancement : dev/test package=invoicing file=StatusRole
 */
class StatusRoleTest extends \Test {

	/**
	 * Le rôle que la norme XP Z12-014 (annexe A, V1.5) donne à chaque statut sur une facture ordinaire, recopié et
	 * non lu dans `getStatusRole()` : deux statuts qui échangeraient leur rôle feraient échouer le test. NULL quand
	 * la norme ne désigne pas un auteur unique.
	 */
	private const ROLES = [
		InvoicingSetting::STATUS_SENT => EventUi::PLATEFORME_E,
		InvoicingSetting::STATUS_SENT_BY_PLATFORM => EventUi::PLATEFORME_E,
		InvoicingSetting::STATUS_API_UPLOADED => EventUi::PLATEFORME_E,
		InvoicingSetting::STATUS_API_VALIDATED => EventUi::PLATEFORME_E,
		InvoicingSetting::STATUS_API_RECEIVED => EventUi::PLATEFORME_E,
		InvoicingSetting::STATUS_API_SENT => EventUi::PLATEFORME_E,
		InvoicingSetting::STATUS_API_ACCEPTED => EventUi::PLATEFORME_E,
		InvoicingSetting::STATUS_API_REJECTED => EventUi::PLATEFORME_E,
		InvoicingSetting::STATUS_API_INVALID => EventUi::PLATEFORME_E,

		InvoicingSetting::STATUS_RECEIVED => EventUi::PLATEFORME_R,
		InvoicingSetting::STATUS_AVAILABLE => EventUi::PLATEFORME_R,
		InvoicingSetting::STATUS_ERROR => EventUi::PLATEFORME_R,

		InvoicingSetting::STATUS_CASHED => EventUi::SELLER,
		InvoicingSetting::STATUS_COMPLETED => EventUi::SELLER,
		InvoicingSetting::STATUS_ASK_FOR_DIRECT_PAYMENT => EventUi::SELLER,
		InvoicingSetting::STATUS_FACTORED => EventUi::SELLER,
		InvoicingSetting::STATUS_FACTORED_CONFIDENTIAL => EventUi::SELLER,
		InvoicingSetting::STATUS_CHANGE_PAYMENT_ACCOUNT => EventUi::SELLER,
		InvoicingSetting::STATUS_NOT_FACTORED => EventUi::SELLER,

		InvoicingSetting::STATUS_SUPPORTED => EventUi::BUYER,
		InvoicingSetting::STATUS_APPROVED => EventUi::BUYER,
		InvoicingSetting::STATUS_APPROVED_PARTIALLY => EventUi::BUYER,
		InvoicingSetting::STATUS_DISPUTE => EventUi::BUYER,
		InvoicingSetting::STATUS_SUSPENDED => EventUi::BUYER,
		InvoicingSetting::STATUS_REFUSED => EventUi::BUYER,
		InvoicingSetting::STATUS_PAYMENT_SENT => EventUi::BUYER,

		// Le même code pour un rejet à l'émission et en réception
		InvoicingSetting::STATUS_REJECTED_BY_PLATFORM => NULL,
		// Posée par le vendeur ou par l'acheteur
		InvoicingSetting::STATUS_CANCELED => NULL,
		// Posé par la plateforme de réception (§ 2.1.1) comme par celle d'émission (§ 2.1.2)
		InvoicingSetting::STATUS_INADMISSIBLE => NULL,
		// Posé par un mandataire que la facture ne nomme pas
		InvoicingSetting::STATUS_REVIEWED => NULL,
	];

	/**
	 * Les rôles qui changent sur une autofacture (§ 3.2.18.2) : le vendeur reçoit la facture et pose les statuts de
	 * traitement, l'acheteur l'émet et la complète. Le règlement et l'affacturage gardent leur auteur.
	 */
	private const ROLES_SELF_BILLED = [
		InvoicingSetting::STATUS_SUPPORTED => EventUi::SELLER,
		InvoicingSetting::STATUS_APPROVED => EventUi::SELLER,
		InvoicingSetting::STATUS_APPROVED_PARTIALLY => EventUi::SELLER,
		InvoicingSetting::STATUS_DISPUTE => EventUi::SELLER,
		InvoicingSetting::STATUS_SUSPENDED => EventUi::SELLER,
		InvoicingSetting::STATUS_REFUSED => EventUi::SELLER,
		InvoicingSetting::STATUS_COMPLETED => EventUi::BUYER,
	];

	/**
	 * Par réflexion et non par une liste recopiée : un statut ajouté au produit demain entre dans le test, et doit
	 * dire qui le donne.
	 */
	private function getStatuses(): array {

		$statuses = [];

		foreach(new \ReflectionClass(InvoicingSetting::class)->getConstants() as $name => $value) {
			if(str_starts_with($name, 'STATUS_')) {
				$statuses[] = $value;
			}
		}

		return $statuses;

	}

	public function testEveryStatusHasRole(): void {

		$statuses = $this->getStatuses();
		$statusesDeclared = array_keys(self::ROLES);
		sort($statuses);
		sort($statusesDeclared);

		$this->assertEquals($statuses, $statusesDeclared, 'chaque statut du produit dit qui le donne');

		foreach(self::ROLES as $status => $role) {
			$this->assertEquals($role, new EventUi()->getStatusRole($status), 'rôle du statut '.$status);
		}

		$this->assertEquals(NULL, new EventUi()->getStatusRole('fr:999'), 'un statut inconnu du produit n\'a pas d\'auteur');

		foreach(self::ROLES as $status => $role) {
			$this->assertEquals(self::ROLES_SELF_BILLED[$status] ?? $role, new EventUi()->getStatusRole($status, selfBilled: TRUE), 'autofacture : rôle du statut '.$status);
		}

	}

	/**
	 * La rangée nomme un auteur là où la norme en désigne un, et aucun ailleurs, dans les deux sens.
	 */
	public function testAuthorFollowsRole(): void {

		$this->setStructure();

		foreach([Invoicing::OUT, Invoicing::IN] as $direction) {

			$eInvoicing = $this->getInvoicing($direction, NULL);

			foreach(self::ROLES as $status => $role) {

				$author = new EventUi()->getStatusAuthor($status, $eInvoicing);

				if($role === NULL) {
					$this->assertEquals('', $author, 'auteur nommé pour '.$status);
					$this->assertEquals('', new EventUi()->getStatusDetails($status, $eInvoicing, [])[1], 'auteur nommé dans les étapes pour '.$status);
				} else {
					$this->assertTrue($author !== '', 'auteur absent pour '.$status);
				}

			}

		}

	}

	/**
	 * Le traitement nomme celui qui reçoit la facture, la complétion celui qui l'émet : le client sur une facture
	 * ordinaire, le fournisseur sur une autofacture, et l'inverse pour « Complétée ». Les noms se comparent à ceux
	 * du règlement, qui ne s'inverse pas : « Règlement reçu » nomme toujours le vendeur, « Règlement émis » ou
	 * « transmis » l'acheteur. Dans la rangée, dans les étapes et dans la phrase de l'historique, dans les deux sens.
	 */
	public function testProcessingNamesRecipient(): void {

		$this->setStructure();

		$processing = [
			InvoicingSetting::STATUS_SUPPORTED,
			InvoicingSetting::STATUS_APPROVED,
			InvoicingSetting::STATUS_APPROVED_PARTIALLY,
			InvoicingSetting::STATUS_DISPUTE,
			InvoicingSetting::STATUS_SUSPENDED,
			InvoicingSetting::STATUS_REFUSED,
		];

		foreach([NULL, InvoicingSetting::SELF_BILLED_TYPE_CODES[0]] as $type) {

			foreach([Invoicing::OUT, Invoicing::IN] as $direction) {

				$eInvoicing = $this->getInvoicing($direction, $type);
				$case = ($type === NULL ? 'facture' : 'autofacture').' '.$direction.' : ';

				$seller = new EventUi()->getStatusAuthor(InvoicingSetting::STATUS_CASHED, $eInvoicing);
				$buyer = new EventUi()->getStatusAuthor(InvoicingSetting::STATUS_PAYMENT_SENT, $eInvoicing);

				$this->assertTrue($seller !== '' and $buyer !== '' and $seller !== $buyer, $case.'vendeur et acheteur indistincts');

				[$recipient, $issuer] = ($type === NULL) ? [$buyer, $seller] : [$seller, $buyer];

				foreach([...$processing, InvoicingSetting::STATUS_COMPLETED] as $status) {

					[$expected, $other] = ($status === InvoicingSetting::STATUS_COMPLETED) ? [$issuer, $recipient] : [$recipient, $issuer];

					$this->assertEquals($expected, new EventUi()->getStatusAuthor($status, $eInvoicing), $case.'rangée, auteur de '.$status);
					$this->assertEquals($expected, new EventUi()->getStatusDetails($status, $eInvoicing, [])[1], $case.'étapes, auteur de '.$status);

					$text = new EventUi()->getStatusText($status, $eInvoicing, []);
					$this->assertTrue(str_contains($text, $expected), $case.'historique, auteur absent pour '.$status);
					$this->assertFalse(str_contains($text, $other), $case.'historique, mauvais auteur pour '.$status);

				}

				// Irrecevable, Rejetée et Annulée ne nomment aucune partie, ni sa plateforme, dont le nom porte le sien
				foreach([InvoicingSetting::STATUS_INADMISSIBLE, InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, InvoicingSetting::STATUS_CANCELED] as $status) {
					$text = new EventUi()->getStatusText($status, $eInvoicing, []);
					$this->assertFalse(str_contains($text, $seller) or str_contains($text, $buyer), $case.'historique, '.$status.' nomme une partie');
				}

			}

		}

	}

	/**
	 * Ce qui prolonge la précision ne se colle à l'auteur que par une virgule, et seulement quand il y a un auteur :
	 * sans lui, la précision commençait par « , » (contrat de `InvoicingUi::getPlatformStatus()`).
	 */
	public function testAfterIsSeparatedFromAuthor(): void {

		$this->setStructure();

		$after = 'APRES';

		$eInvoicing = $this->getInvoicing(Invoicing::OUT, NULL);

		$eInvoicing['pdpStatus'] = InvoicingSetting::STATUS_REFUSED;
		$this->assertTrue(str_contains(InvoicingUi::getPlatformStatus($eInvoicing, $after), ', '.$after), 'virgule absente après l\'auteur');

		$eInvoicing['pdpStatus'] = InvoicingSetting::STATUS_REJECTED_BY_PLATFORM;
		$h = InvoicingUi::getPlatformStatus($eInvoicing, $after);
		$this->assertTrue(str_contains($h, $after), 'précision perdue sans auteur');
		$this->assertFalse(str_contains($h, ','), 'virgule sans auteur');

		$eInvoicing['pdpStatus'] = InvoicingSetting::STATUS_REFUSED;
		$this->assertFalse(str_contains(InvoicingUi::getPlatformStatus($eInvoicing), ','), 'virgule sans rien après l\'auteur');

	}

	/**
	 * Chaque étape porte un libellé entier. Le visa rendait une chaîne là où les autres statuts rendent une paire
	 * libellé et auteur, et ses étapes s'écrivaient « V » puis « i ».
	 */
	public function testEveryStepHasLabel(): void {

		$this->setStructure();

		foreach([Invoicing::OUT, Invoicing::IN] as $direction) {

			$eInvoicing = $this->getInvoicing($direction, NULL);

			foreach([...$this->getStatuses(), 'fr:999'] as $status) {

				[$label, $who] = new EventUi()->getStatusDetails($status, $eInvoicing, []);

				$this->assertTrue(mb_strlen($label) > 1, 'libellé tronqué pour '.$status.' : '.$label);

				if(new EventUi()->getStatusRole($status) !== NULL) {
					$this->assertTrue($who !== '', 'auteur vide pour '.$status);
				}

			}

		}

	}

	private function setStructure(): void {

		// Un identifiant qu'aucune structure ne porte : seul son nom est lu, pour nommer la structure qui agit
		\structure\Structure::setConnected(new \structure\Structure(['id' => PHP_INT_MAX, 'name' => 'Structure de test']));

	}

	private function getInvoicing(string $direction, ?int $type): Invoicing {

		return new Invoicing([
			'direction' => $direction,
			'type' => $type,
			// Une facture qui reste à régler : le règlement reçu montre alors son montant
			'priceIncludingVat' => 100.0,
			'amountDueForPayment' => 100.0,
			'buyer' => new \thirdParty\ThirdParty(),
			'seller' => new \thirdParty\ThirdParty(),
			'pdpStatus' => NULL,
			// Un refus ou un rejet lit son motif : ni l'un ni l'autre n'écarte ici un doublon
			'duplicate?' => fn() => ['reason' => FALSE, 'eInvoicingFirst' => new Invoicing()],
		]);

	}

}
