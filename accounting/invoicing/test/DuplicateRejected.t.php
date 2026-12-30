<?php
namespace invoicing;

/**
 * Une facture rejetée ou refusée pour doublon (`InvoicingSetting::DUPLICATE_REASONS`) n'est pas une erreur à reprendre quand la structure a transmis
 * sa première occurrence : la norme écarte le doublon sans toucher la première, qui poursuit son cycle de vie
 * (XP Z12-014 annexe A V1.5, § 2.1.1 et § 3.2.1.4). Sans première occurrence connue, rien ne prouve qu'une facture
 * suit son cours, et le rejet se reprend comme les autres : la structure réémet sous un autre numéro.
 *
 * La première occurrence est une autre facture du même sens, du même vendeur, du même numéro et de la même année,
 * transmise et ni refusée, ni rejetée, ni annulée (`InvoicingLib::delegateDuplicate()`). Le motif vit sur
 * l'événement : `duplicate?` le lit avec elle, et la sélection minimale le porte comme la complète. C'est la sélection
 * minimale que lisent les listes de factures de vente (`InvoicingLib::delegate()`), d'où sa lecture ici.
 *
 * Lancement : dev/test package=invoicing file=DuplicateRejected
 */
class DuplicateRejectedTest extends \account\AccountingTest {

	/** Un partenaire qu'aucune connexion ne porte : la facture n'est lue que par ses statuts, jamais envoyée */
	const PARTNER = 999999999;

	private int $eventRank = 0;

	/** Tiré à chaque cas : les factures d'un cas partagent leur numéro, aucune autre facture de la structure ne l'a */
	private string $numberSuffix;

	public function setUp(): void {

		parent::setUp();

		$this->numberSuffix = (string)mt_rand(100000, 999999);

	}

	public function testRejectedWithFirstIsNotAnError(): void {

		$eInvoicingFirst = $this->createFirst('AI-DOUBLON-1');
		$eInvoicing = $this->createInvoicing(InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, EventSetting::REASON_DUPLICATE, 'AI-DOUBLON-1');

		$this->assertTrue($eInvoicing->isDuplicateRejected(), 'un rejet au motif DOUBLON, première occurrence transmise : doublon écarté');
		$this->assertTrue($eInvoicing->getDuplicateFirst()->is($eInvoicingFirst), 'la première occurrence est la facture transmise du même numéro');
		$this->assertFalse($eInvoicing->isError(), 'un doublon écarté n\'est pas une erreur à reprendre');

	}

	public function testRefusedWithFirstIsNotAnError(): void {

		$this->createFirst('AI-DOUBLON-2');
		$eInvoicing = $this->createInvoicing(InvoicingSetting::STATUS_REFUSED, EventSetting::REASON_DUPLICATE, 'AI-DOUBLON-2');

		$this->assertTrue($eInvoicing->isDuplicateRejected(), 'un refus au motif DOUBLON, première occurrence transmise : doublon écarté');
		$this->assertFalse($eInvoicing->isError(), 'un doublon refusé n\'est pas une erreur à reprendre');

	}

	/** Le cas vu en dev : aucune autre facture de la structure n'a le numéro rejeté. */
	public function testWithoutFirstStaysAnError(): void {

		$eInvoicing = $this->createInvoicing(InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, EventSetting::REASON_DUPLICATE, 'AI-DOUBLON-3');

		$this->assertTrue($eInvoicing->isDuplicateReason(), 'le motif reste DOUBLON');
		$this->assertFalse($eInvoicing->isDuplicateRejected(), 'sans première occurrence, rien n\'est écarté');
		$this->assertTrue($eInvoicing->isError(), 'sans première occurrence, le rejet se reprend');

	}

	/** Le contrôle d'unicité du PPF dit un doublon comme le motif DOUBLON, avec ou sans première occurrence connue. */
	public function testUniquenessIsDuplicate(): void {

		$this->createFirst('AI-DOUBLON-11');
		$eInvoicing = $this->createInvoicing(InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, EventSetting::REASON_REJ_UNI, 'AI-DOUBLON-11');

		$this->assertTrue($eInvoicing->isDuplicateRejected(), 'un rejet pour unicité, première occurrence transmise : doublon écarté');
		$this->assertFalse($eInvoicing->isError());

		$eInvoicingAlone = $this->createInvoicing(InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, EventSetting::REASON_REJ_UNI, 'AI-DOUBLON-12');

		$this->assertTrue($eInvoicingAlone->isDuplicateReason(), 'un rejet pour unicité est un doublon');
		$this->assertTrue($eInvoicingAlone->isError(), 'sans première occurrence, le rejet se reprend');
		$this->assertTrue($this->getSaleInvoice($eInvoicingAlone)->acceptCancelRefused(), 'sans première occurrence, la facture s\'annule pour être réémise');

	}

	/**
	 * Une fiche reçue puis rejetée pour unicité parce qu'une autre fiche porte son numéro reste la première occurrence :
	 * la plateforme l'a reçue. L'autre fiche, rejetée, la désigne toujours : le doublon de numéro reste visible.
	 */
	public function testReceivedThenRejectedStaysFirst(): void {

		$eInvoicingReceived = $this->createFirst('AI-DOUBLON-13');
		$this->createEvent($eInvoicingReceived, InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, EventSetting::REASON_REJ_UNI);

		$this->assertEquals(InvoicingSetting::STATUS_RECEIVED, EventLib::getLastByInvoicing(InvoicingLib::getById($eInvoicingReceived['id']))['statusCode'], 'la fiche reçue passe pour rejetée');

		$eInvoicing = $this->createInvoicing(InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, EventSetting::REASON_REJ_UNI, 'AI-DOUBLON-13');

		$this->assertTrue($eInvoicing->getDuplicateFirst()->is($eInvoicingReceived), 'l\'autre fiche ne désigne plus la fiche reçue');

	}

	/** Une première occurrence refusée, rejetée ou annulée ne poursuit aucun cycle de vie. */
	public function testDeadFirstIsNotKept(): void {

		$this->createFirst('AI-DOUBLON-4', InvoicingSetting::STATUS_CANCELED);
		$eInvoicing = $this->createInvoicing(InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, EventSetting::REASON_DUPLICATE, 'AI-DOUBLON-4');

		$this->assertFalse($eInvoicing->isDuplicateRejected(), 'une première occurrence annulée ne compte pas');

	}

	/** Le doublon compare l'année de la date (BT-2) : le même numéro une autre année est une autre facture. */
	public function testOtherYearIsNotKept(): void {

		$this->createFirst('AI-DOUBLON-5', InvoicingSetting::STATUS_RECEIVED, date('Y-m-d', \Clock::shift('- 1 year')));
		$eInvoicing = $this->createInvoicing(InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, EventSetting::REASON_DUPLICATE, 'AI-DOUBLON-5');

		$this->assertFalse($eInvoicing->isDuplicateRejected(), 'le même numéro l\'année d\'avant ne compte pas');

	}

	public function testOtherReasonStaysAnError(): void {

		$this->createFirst('AI-DOUBLON-6');
		$eInvoicing = $this->createInvoicing(InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, EventSetting::REASON_REJ_SEMAN, 'AI-DOUBLON-6');

		$this->assertFalse($eInvoicing->isDuplicateReason(), 'un rejet pour un autre motif n\'est pas un doublon');
		$this->assertTrue($eInvoicing->isError(), 'un rejet pour un autre motif reste une erreur');

	}

	/** Un litige au motif DOUBLON ne clôt pas la facture : il reste à traiter. */
	public function testDisputeDuplicateStaysAnError(): void {

		$this->createFirst('AI-DOUBLON-7');
		$eInvoicing = $this->createInvoicing(InvoicingSetting::STATUS_DISPUTE, EventSetting::REASON_DUPLICATE, 'AI-DOUBLON-7');

		$this->assertFalse($eInvoicing->isDuplicateReason(), 'un litige n\'écarte pas la facture');
		$this->assertTrue($eInvoicing->isError(), 'un litige reste une erreur');

	}

	/** Le motif qui compte est celui du dernier statut : un rejet plus récent pour un autre motif l'emporte. */
	public function testLastEventDecides(): void {

		$this->createFirst('AI-DOUBLON-8');
		$eInvoicing = $this->createInvoicing(InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, EventSetting::REASON_DUPLICATE, 'AI-DOUBLON-8');

		$this->createEvent($eInvoicing, InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, EventSetting::REASON_REJ_SEMAN);

		$eInvoicing = InvoicingLib::getById($eInvoicing['id'], Invoicing::getMinimumSelection());

		$this->assertFalse($eInvoicing->isDuplicateReason(), 'le dernier rejet n\'est pas au motif DOUBLON');

	}

	public function testSaleInvoiceCancelOnlyWithoutFirst(): void {

		$this->createFirst('AI-DOUBLON-9');
		$eInvoicingKept = $this->createInvoicing(InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, EventSetting::REASON_DUPLICATE, 'AI-DOUBLON-9');
		$eInvoicingAlone = $this->createInvoicing(InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, EventSetting::REASON_DUPLICATE, 'AI-DOUBLON-10');

		$this->assertFalse($this->getSaleInvoice($eInvoicingKept)->acceptCancelRefused(), 'le doublon d\'une facture transmise ne s\'annule pas');
		$this->assertTrue($this->getSaleInvoice($eInvoicingAlone)->acceptCancelRefused(), 'sans première occurrence, la facture s\'annule pour être réémise');

	}

	/** La première occurrence : la même facture, transmise et reçue par le client. */
	private function createFirst(string $number, string $pdpStatus = InvoicingSetting::STATUS_RECEIVED, string $date = ''): Invoicing {

		return $this->createInvoicing($pdpStatus, NULL, $number, $date);

	}

	/** La facture électronique émise relue par la sélection minimale, après le statut et son motif. */
	private function createInvoicing(string $pdpStatus, ?string $reason, string $number, string $date = ''): Invoicing {

		$partnerId = 990000000 + mt_rand(0, 9999999);

		$eInvoicing = new Invoicing([
			'partnerId' => $partnerId,
			'partner' => self::PARTNER,
			'direction' => Invoicing::OUT,
			'profile' => Invoicing::FINAL,
			// Le numéro du cas suivi du tirage du cas : aucune facture de la structure ne passe pour sa première occurrence
			'number' => $number.'-'.$this->numberSuffix,
			'type' => 380,
			'date' => ($date === '') ? \Clock::date() : $date,
			'status' => Invoicing::SYNCHRONIZED,
			'invoice' => new \selling\Invoice(),
			'priceExcludingVat' => 100.0,
			'priceIncludingVat' => 100.0,
			'netPriceIncludingVat' => 100.0,
			'hasVat' => FALSE,
			'vat' => 0.0,
			'pdpStatus' => $pdpStatus,
			'createdAt' => \Clock::datetime(),
		]);

		// Sans build() : la facture naît de la synchronisation de la plateforme, que le cas remplace ici
		InvoicingLib::create($eInvoicing);

		$this->createEvent($eInvoicing, $pdpStatus, $reason);

		return InvoicingLib::getById($eInvoicing['id'], Invoicing::getMinimumSelection());

	}

	/** Le rang de l'événement chez la plateforme suit son arrivée : le dernier venu porte le plus grand. */
	private function createEvent(Invoicing $eInvoicing, string $statusCode, ?string $reason): void {

		$this->eventRank++;

		// Sans build() : un événement naît de la synchronisation de la plateforme, qui pose le motif tel quel
		EventLib::create(new Event([
			'partnerId' => $eInvoicing['partnerId'] * 10 + $this->eventRank,
			'partner' => self::PARTNER,
			'invoicing' => $eInvoicing,
			'statusCode' => $statusCode,
			'statusText' => $statusCode,
			'reason' => $reason,
			'createdAt' => \Clock::datetime(),
		]));

	}

	/** Une facture de vente validée, sans règlement ni écriture, dont l'envoi a été rejeté. */
	private function getSaleInvoice(Invoicing $eInvoicing): \selling\Invoice {

		$eInvoice = new \selling\Invoice([
			'status' => \selling\Invoice::GENERATED,
			'profile' => \selling\Invoice::FINAL,
			'passSubscription' => FALSE,
			'passDeposit' => FALSE,
			'accountingHash' => NULL,
			'cPayment' => new \Collection(),
			'invoicing' => $eInvoicing,
			'structure' => $this->eStructure,
		]);

		$eInvoice['invoicing?'] = fn() => $eInvoicing;

		return $eInvoice;

	}

}
