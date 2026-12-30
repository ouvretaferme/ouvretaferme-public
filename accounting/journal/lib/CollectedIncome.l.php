<?php
namespace journal;

/**
 * Les recettes d'un micro-BA tenu en comptabilité, à la date où elles sont encaissées. « l'ensemble des sommes
 * effectivement encaissées au cours de l'année civile, même si elles se rapportent à des créances nées au cours d'une
 * année antérieure » (BOI-BA-REG-10-20-10 § 80) : la tenue des comptes, en trésorerie ou à l'engagement, n'y change rien.
 *
 * Une vente portée au compte d'un client ne compte donc pas à la date de sa facture, mais à celle de chaque règlement,
 * pour sa part hors taxes. Les lectures de la classe 7 retirent les lignes de `replaced` et ajoutent celles de `added`,
 * chacune à travers sa propre liste de comptes : le livre et le seuil ne lisent pas les mêmes, et aucun des deux ne les lit
 * tous. Une vente payée au comptant, sans compte de client dans son groupe, n'est ni retirée ni ajoutée, sauf le port que
 * son écriture crédite à un compte de charge et que la classe 7 ne voit pas (`getShipping()`).
 *
 * Tous les exercices de la structure se lisent, quel que soit celui demandé : la vente que solde un règlement de janvier
 * est souvent dans l'exercice d'avant, et l'avance de décembre se rattache à une facture de l'année d'après.
 *
 * Sans lettre ni pièce, le règlement nommé d'un client paie d'abord sa vente du même montant, déjà écrite : ce montant est un indice
 * de ce que le client a voulu payer, pas une preuve. Sinon il paie la plus ancienne : « A égalité d'intérêt, l'imputation se fait
 * sur la plus ancienne » (code civil, art. 1342-10, LEGIARTI000032035255). Son hors taxes est alors estimé quand les ventes dues ce
 * jour-là n'ont pas toutes le même taux, sauf s'il solde tout ce que le client doit (`getPaidSales()`).
 *
 * Le reste est choisi ici, aucun texte lu ne le donnant, comme la priorité au montant : un règlement partiel se répartit au
 * prorata sur les lignes de sa vente et le dernier prend le reste. Sur un compte qui mêle plusieurs clients, un règlement que rien ne
 * nomme peut être celui de n'importe lequel, et paie dans cet ordre :
 * - rien de ce que les règlements nommés paieront, ceux d'après compris (`getFree()`) ;
 * - la vente de son montant (`settleByAmount()`) ;
 * - ce que le compte doit encore, ventes nommées comprises, au taux moyen (`gatherCollective()`) ;
 * - une vente déjà éteinte, qui lui donne son hors taxes : une perte, puis une vente dont rien ne dit si elle est payée, puis celle
 *   qui est compensée ou remise (`releasePending()`) ;
 * - rien, et il compte TVA comprise, à vérifier (`getUnknownLines()`).
 * Un règlement nommé ne paie jamais la vente d'un autre client nommé. Celui que rien ne nomme peut avoir le montant exact d'une autre
 * vente que la sienne, et aucune écriture ne le dit : la somme reçue est juste, seul son taux peut être faux. De même quand le client
 * nommé doit une vente de ce montant et en payait une que rien ne nomme, ou une partie d'une plus grosse : c'est la limite de l'indice.
 *
 * L'avoir suit la même règle : il annule la vente de son montant, au même hors taxes et aux mêmes comptes, déjà écrite, seule ou
 * toutes équivalentes (`cancelByAmount()`). Celui que rien ne nomme et qui n'en trouve pas réduit ce que le compte doit, et reste à
 * vérifier pour son montant, comme celui qui a réduit une vente d'un autre taux (`misplace()`) et comme la perte sans vente. Sans nom, il
 * peut annuler la vente d'un autre client. Un règlement sans nom dont la vente est annulée l'année d'après peut passer à une vente écrite
 * ensuite : les recettes sont justes, mais la première année dit encore due la vente qu'il avait payée.
 *
 * Un remboursement ou un chèque revenu impayé, nommé ou non, rend d'abord les avoirs qui l'attendent, en partie ou plusieurs ensemble,
 * puis le règlement de son montant. À défaut, il retire les derniers règlements, et le hors taxes est estimé quand ils ont plusieurs
 * taux (`refund()`). Sans nom, la somme est juste, mais elle peut être celle d'un autre client. Un acompte rendu qu'un règlement sans
 * nom a peut-être payé est à vérifier. Quand son client doit aussi une vente du même montant, le règlement de ce montant paie le plus
 * ancien des deux : si c'est l'acompte, il se retire une fois rendu, sans rien à vérifier.
 *
 * Tout le journal se lit à chaque fois : une vente saisie ensuite peut changer le taux retenu pour une année déjà lue.
 */
class CollectedIncomeLib {

	/** Le 419 n'a que le 4191 : le 4196 et le 4198 ne sont pas des avances. */
	const CUSTOMER_CLASSES = [\account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS, '413', \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DOUBTFUL_CLASS, '418', \account\AccountSetting::THIRD_ACCOUNT_RECEIVED_DEPOSIT_CLASS];

	/** Les aides et les produits à recevoir, dont la part constatée et pas encore reçue se dit à côté du total (`readGrants()`). */
	const GRANT_CLASSES = [\account\AccountSetting::THIRD_ACCOUNT_GRANT_TO_GET_CLASS, '448', '468'];

	/** Une aide s'écrit aussi au 467 : son versement, et celui que le 441, le 448 ou le 468 ne dit pas en produit, se cherche (`readUncounted()`). */
	const GRANT_THIRD_CLASSES = [...self::GRANT_CLASSES, \account\AccountSetting::OTHER_DEBTOR_CLASS];

	/** Les comptes de l'État ne reçoivent que des aides : au 467 et au 468, un versement peut être tout autre chose. */
	const GRANT_STATE_CLASSES = [\account\AccountSetting::THIRD_ACCOUNT_GRANT_TO_GET_CLASS, '448'];

	/**
	 * Ce qui manque aux recettes d'une aide : ce qu'une extourne retire sans que rien soit rendu, le versement d'une aide reprise à
	 * l'ouverture, celui d'une aide constatée, le même reconnu à son seul montant sur un autre compte. En moins, l'aide que l'année de sa
	 * constatation compte sans l'avoir reçue. Et à part, le versement que rien n'explique, à vérifier.
	 */
	const UNCOUNTED_REVERSAL = 'reversal';
	const UNCOUNTED_OPENED = 'opened';
	const UNCOUNTED_GRANT = 'grant';
	const UNCOUNTED_AMOUNT = 'amount';
	const UNCOUNTED_ACCRUED = 'accrued';
	const UNCOUNTED_TO_CHECK = 'to-check';

	/** Un compte collectif mêle les ventes de plusieurs clients quand ses lignes ne portent pas de tiers. */
	const COLLECTIVE_CLASSES = ['411', '4111', '413', '4131', '416', '418', '4181', '4188', '4191'];

	const COLLECTED_VAT_CLASSES = [\account\AccountSetting::VAT_SELL_CLASS_PREFIX, \account\AccountSetting::VAT_TO_REGULATE_CLASS];
	const DEDUCTIBLE_VAT_CLASSES = [\account\AccountSetting::VAT_BUY_CLASS_PREFIX, \account\AccountSetting::VAT_BUY_UNPAID_DEDUCTED_CLASS, \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS, \account\AccountSetting::VAT_BUY_PENDING_CLASS];

	/** La créance que le client ne paiera pas : au 654, ou au 671, qui reçoit aussi une pénalité ou un don. */
	const UNCOLLECTED_CLASSES = ['654', self::EXCEPTIONAL_LOSS_CLASS];
	const EXCEPTIONAL_LOSS_CLASS = '671';

	/** Ce qu'une vente perd sans que rien soit reçu : la créance irrécouvrable, l'écart de règlement, l'escompte. */
	const LOSS_CLASSES = [...self::UNCOLLECTED_CLASSES, \account\AccountSetting::CHARGES_OTHER_CLASS, '665'];

	/**
	 * Le compte courant et le compte de l'exploitant, puis les dettes qu'une créance éteint par compensation. Le compte d'un
	 * client vaut encaissement « s'il était simultanément débité et crédité des achats effectués par l'agriculteur et des
	 * sommes qui lui sont dues à raison des livraisons effectuées » (BOI-BA-REG-10-20-10 § 110). Le 439 et le 646
	 * suivent le droit commun : « La compensation est l'extinction simultanée d'obligations réciproques entre deux
	 * personnes » (code civil, art. 1347, LEGIARTI000032042233).
	 */
	const COMPENSATION_CLASSES = [...self::OWNER_CLASSES, \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASS, '439', \account\AccountSetting::PERSONAL_SOCIAL_CHARGE_CLASS];
	const OWNER_CLASSES = [(string)\account\AccountSetting::OWNER_S_ACCOUNT_CLASS, \account\AccountSetting::ASSOCIATE_ACCOUNT_CLASS];

	/** L'écart de règlement et la remise laissent lire l'encaissement à côté d'eux (`isCompensation()`). */
	const GAP_CLASSES = [...self::LOSS_CLASSES, '709', '758'];

	/** Le 634 est une taxe que l'acheteur retient, comme la commission et la cotisation du 6284. */
	const COMMISSION_CLASSES = [self::EXTERNAL_SERVICES_CLASS, '634'];
	const EXTERNAL_SERVICES_CLASS = '62';
	const RETAINED_CLASSES = ['6284', '634'];

	/** Un rabais obtenu et une retenue rendue, à côté des classes d'achat (`getChargeClass()`). */
	const CHARGE_DISCOUNT = 'discount';
	const CHARGE_RETAINED = 'retained';

	/** Un don ou un cadeau accordé sur la vente, sans argent dans son écriture : personne n'en reçoit rien, comme au 709. */
	const DISCOUNT_CLASS = '6238';

	/** Les honoraires et les frais d'actes : au 622 eux aussi, mais aucun intermédiaire ne les retient sur une vente. */
	const PAID_FEES_CLASSES = ['6226', '6227'];

	/** Les comptes de charge qu'une vente crédite du port facturé au client, à la place du 7085 (`getShipping()`). */
	const SHIPPING_CLASSES = [\account\AccountSetting::SHIPPING_CHARGE_ACCOUNT_CLASS, \account\AccountSetting::CHARGE_TELECOMMUNICATIONS_ACCOUNT_CLASS];

	/** Les achats et les services extérieurs, qu'une écriture crédite de ce qu'elle refacture. Au crédit du 603, un stock augmente. */
	const INVOICED_CHARGE_CLASSES = ['60', '61', self::EXTERNAL_SERVICES_CLASS];

	/** Ce qu'on achète à un client, une immobilisation comprise : la dette éteint ce qu'il doit (`COMPENSATION_CLASSES`). */
	const PURCHASE_CLASSES = ['20', '21', '23', '24', '60', '61'];

	/** Les rabais obtenus d'un fournisseur : au débit d'un client, ils réduisent un achat et ne refacturent rien. */
	const PURCHASE_DISCOUNT_CLASSES = ['609', '619', '629'];

	/**
	 * Ce qui n'encaisse ni ne vend rien : ces lignes restent aux lectures de la classe 7, qui les écartent déjà, et ce qu'un
	 * client en paie est à vérifier.
	 */
	const NEUTRAL_CLASSES = [\account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEPRECIATION_CLASS, '71', '72', '73', \account\AccountSetting::INVESTMENT_GRANT_TO_RESULT_CLASS, '777', '78', '79'];

	/**
	 * Les groupes de l'ouverture et de la clôture, où rien n'est encaissé. Le seuil les écarte de la classe 7
	 * (`\overview\ThresholdLib::getMicroBaReceipts()`), mais le livre n'en écarte que les constatations et leur extourne
	 * (`IncomeBookLib::getSections()`) : les autres sont à écarter chez lui, et non dans `replaced`, que le seuil retirerait
	 * une seconde fois.
	 */
	const HASH_LETTERS_EXCLUDED = [JournalSetting::HASH_LETTER_RETAINED, JournalSetting::HASH_LETTER_ACCRUAL, JournalSetting::HASH_LETTER_DEFERRAL];

	/**
	 * Le hors taxes vient de la vente ou de l'écriture du règlement ; du taux moyen de son compte, d'une vente d'un autre
	 * montant que seul le numéro de pièce désigne sur un compte à plusieurs clients, de la plus ancienne de ventes à plusieurs
	 * taux (`getPaidSales()`), ou d'un remboursement qui peut en rendre plusieurs (`refund()`) ; ou il manque.
	 */
	const RATE_EXACT = 'exact';
	const RATE_ESTIMATED = 'estimated';
	const RATE_NONE = 'none';

	/** L'arrondi d'une vente en plusieurs lignes, qui n'est pas un autre taux (`hasSeveralRates()`). */
	const ROUNDING_GAP = 0.02;

	/** Un nom sur ces lignes, ou sur celle d'un client, est celui d'un client : la vente, ses remises, la banque et la caisse. */
	const NAMING_CLASSES = [IncomeBookLib::SALES_CLASS, '5'];

	const NATURE_CUSTOMER = 'customer';
	const NATURE_SALE = 'sale';
	const NATURE_COLLECTED_VAT = 'collected-vat';
	const NATURE_DEDUCTIBLE_VAT = 'deductible-vat';
	const NATURE_TREASURY = 'treasury';
	const NATURE_COMPENSATION = 'compensation';
	const NATURE_COMMISSION = 'commission';
	const NATURE_LOSS = 'loss';
	const NATURE_NEUTRAL = 'neutral';
	const NATURE_OTHER = 'other';

	/**
	 * Ce qui solde une créance. Un règlement compte, et la part d'un achat fait au client que la banque ne lui a pas payée ; le
	 * reste non. `CREDIT_OTHER` est ce que l'écriture ne dit pas.
	 */
	const CREDIT_RECEIPT = 'receipt';
	const CREDIT_CANCELLATION = 'cancellation';
	const CREDIT_LOSS = 'loss';
	const CREDIT_PURCHASE = 'purchase';
	const CREDIT_COMPENSATION = 'compensation';
	const CREDIT_OTHER = 'other';
	const CREDIT_TRANSFER = 'transfer';
	const CREDIT_REFUND = 'refund';

	/** Ce qui solde la vente d'un client, qu'il la paie ou non. */
	const CREDITS_OF_A_SALE = [self::CREDIT_RECEIPT, self::CREDIT_CANCELLATION, self::CREDIT_LOSS, self::CREDIT_TRANSFER];

	/**
	 * L'ordre des ventes éteintes que prend un règlement. Celle passée au 654 ou au 671 est encore due (code civil, art. 1342-10,
	 * LEGIARTI000032035255). Celle qu'un achat au même client a compensée est déjà payée (art. 1347, LEGIARTI000032042233), et une remise,
	 * un escompte ou un écart de règlement éteint la sienne pour de bon. Entre les deux, celles dont rien ne dit si elles sont payées.
	 *
	 * Limite : le règlement qui arrive à une vente compensée la prend pour impayée, et la retire de l'année où sa compensation
	 * l'avait comptée (`cancelCompensation()`), alors qu'il devrait compter en plus d'elle.
	 */
	const EXTINGUISHED_OWED = 0;
	const EXTINGUISHED_UNPROVEN = 1;
	const EXTINGUISHED_SETTLED = 2;

	/** Un fournisseur payé dans l'écriture d'un règlement : il n'éteint que l'achat du même client (`payPurchases()`). */
	const CREDIT_SUPPLIER = 'supplier';

	/** Le compte d'un règlement dont la vente n'est pas dans les écritures, et le même quand sa TVA n'y est pas non plus. */
	const UNKNOWN_SALE = 'unknown';
	const UNKNOWN_VAT = 'unknown-vat';

	/** Ce qu'un client doit sans que l'écriture dise une vente : une consigne, un matériel cédé, un autre tiers. */
	const TO_CHECK = 'to-check';

	const DATE_LAST = '9999-12-31';

	private \Collection $cFinancialYear;
	private array $categories = [];
	private array $hasVat = [];
	private array $nextEndDates = [];

	/** Les comptes de vente, par clé : numéro, compte, taux, s'il passe à l'encaissement, et si un intermédiaire a vendu. */
	private array $accounts = [];

	/** Les créances, chacune son reste dû TTC (`left`) et ce qu'il porte de hors taxes, compte par compte (`lines`). */
	private array $receivables = [];

	/** Ce que chaque créance a pris et rendu, daté. À part : une créance se relit à chaque règlement, et son passé non. */
	private array $movements = [];

	/** Les années dont l'ouverture reprend des créances de ventes qui ne sont pas dans les écritures. */
	private array $openedYears = [];

	/** Ce que l'ouverture de chaque exercice reporte au débit d'un compte de client, par exercice puis par compte (`drawOpened()`). */
	private array $openedAmounts = [];

	/** Le montant de chaque vente et son hors taxes par compte, avant tout règlement : ce qu'un avoir y cherche. */
	private array $sold = [];

	private array $receivablesByLettering = [];
	private array $receivablesByDocument = [];
	private array $receivablesByOpening = [];
	private array $receivablesByUnnamedOpening = [];

	/**
	 * Les créances de chaque client, et du tiers qu'une autre ligne nomme, de la plus ancienne à la plus récente : un règlement
	 * prend la première encore due sans relire celles qui sont soldées. Chacune sa date et son rang, pour se trier.
	 */
	private array $openReceivables = [];
	private array $unsortedKeys = [];

	/** Les créances qu'explique une charge au crédit : refacturée, ou bien rendue par le client (`readGivenBack()`). */
	private array $chargedReceivables = [];

	/** Ce que chaque client a retenu sur ses ventes, et en moins ce qu'il en a rendu. */
	private array $retentions = [];

	private array $credits = [];
	private array $creditsPending = [];

	/** Les avoirs que la banque a rendus, tels qu'ils étaient avant (`holdRefunded()`), par rang de crédit. */
	private array $paired = [];

	/** Les ventes qu'un avoir sans pièce ni lettre a annulées, par montant : `date`, `left`, `lines` et `customer` */
	private array $cancelledSales = [];

	/** Le premier règlement de chaque clé de client (`hasPaidBefore()`) */
	private ?array $firstReceiptDates = NULL;

	/**
	 * Le compte d'un client est parfois aussi celui d'un fournisseur : ce que la banque y a payé sans rien rendre de connu, que
	 * ses règlements soldent après ses ventes.
	 */
	private array $paidReceivables = [];

	/** Les comptes qui mêlent plusieurs clients, par clé, chacun les créances qu'un nom y porte. */
	private array $collective = [];

	/**
	 * Ce que chaque client laisse à payer aux règlements que rien ne nomme (`getFree()`), par premier jour et par compte : `lowest` par
	 * date, et `taken`, ce qu'ils en ont déjà pris.
	 */
	private array $free = [];

	/** Le premier jour depuis lequel les créances se suivent : un livre des recettes ou un exercice manquant les oublie (`forgetBefore()`). */
	private string $startDate;

	/** Le premier règlement que rien ne nomme et dont la vente reste à trouver, par compte, comme `$free`. */
	private array $unnamedDates = [];

	private array $receipts = [];

	/**
	 * Ce que les achats, les crédits à vérifier et les pertes sur un client ont éteint. Le client qui le paie quand même défait la
	 * compensation ou en a le hors taxes (`releasePending()`), et la banque qui paie le crédit à vérifier le rétablit (`refund()`).
	 */
	private array $extinguished = [];

	private array $lines = ['added' => [], 'replaced' => [], 'toCheck' => [], 'toCheckPaid' => [], 'unproven' => [], 'unpaid' => [], 'grants' => [], 'uncounted' => [], 'hashes' => [], 'ancillaryPaid' => [], 'ancillaryIds' => []];

	/**
	 * Ce que les exercices donnés comptent à l'encaissement.
	 *
	 * - `added`, les encaissements hors taxes, par ligne de vente, port compris : `rate` dit d'où vient leur hors taxes, `RATE_NONE`
	 *   pour un règlement sans vente connue, compté TVA comprise au 70, et `carried` la part de ce montant qui paie une créance
	 *   reprise à une ouverture, dont rien ne dit si elle est agricole ;
	 * - `replaced`, les lignes de la classe 7, et l'écart de règlement au 658, que ces encaissements remplacent ;
	 * - `toCheck`, ce qu'un compte de client a perdu sans qu'on sache si la somme a été reçue, et ce qu'un client a payé sans
	 *   que l'écriture dise une vente : hors du total, à afficher à côté de lui ;
	 * - `toCheckPaid`, à l'inverse, ce que la banque a payé sur un compte de client sans rien y rendre de connu, et l'avoir dont
	 *   rien ne dit s'il a été rendu, ou quelle vente il annule. Tous s'affichent chacun son montant : leur différence en cacherait un ;
	 * - `toCheckCounted`, les règlements comptés TVA comprise, faute de vente retrouvée : à vérifier eux aussi, mais déjà dans
	 *   `added` pour leur montant entier, que rien ne doit donc ajouter une seconde fois. En moins quand la banque les rend ;
	 * - `unproven`, hors taxes par ligne de vente, les ventes de `replaced` et les créances reprises qu'une somme de `toCheck` solde ou
	 *   remplace : elles ne comptent pas à cette date, et rien ne dit si elles ont été payées. Une somme de `toCheck` qui ne solde aucune
	 *   vente n'y est pas, ni la vente que son client paie ensuite la même année. Payée une autre année, elle y reste à la première.
	 *   Trois sommes y sont aussi, et comptent à cette date : la part soldée au compte courant ou à celui de l'exploitant à côté d'une
	 *   perte, la même quand aucune vente ne se trouve, et le règlement du montant d'une vente compensée qui en paie une autre, sauf si
	 *   une vente passée en perte a ce montant elle aussi : encore due, elle l'explique ;
	 * - `unpaid`, les ventes encore dues au 31 décembre de chaque année, sans ce qui sera à vérifier : `intermediated` est la part
	 *   vendue par un intermédiaire, qui l'a peut-être encaissée avant de la reverser, et `recent` celle des ventes de l'année
	 *   et de la précédente, où une créance reprise ne compte que l'année de son ouverture. Rien ne dit quelle vente reste due
	 *   dans une masse de créances sans nom : les ventes d'un compte et d'un exercice y sont toutes récentes dès que l'une l'est ;
	 * - `grants`, les aides et produits à recevoir que la classe 7 compte dans l'année sans qu'ils y soient encaissés ;
	 * - `uncounted`, ce que le total de chaque année devrait gagner, ou perdre quand le montant est négatif, pour que chaque aide compte à
	 *   son versement : hors du total, chacune sa forme (`UNCOUNTED_*`), et `yearCounted`, l'année où la classe 7 compte ce versement, que
	 *   sa propre ligne en moins retire déjà. Un montant à vérifier (`UNCOUNTED_TO_CHECK`) ne s'y ajoute pas ;
	 * - `hashes`, les groupes lus ;
	 * - `ancillaryPaid`, les règlements des ventes d'une catégorie annexe portées au compte d'un client, et `ancillaryIds`, les
	 *   lignes de ces ventes : ils disent si elles sont payées, et rien ne les ajoute à un total.
	 *
	 * Une ligne rangée dans une catégorie annexe reste à la date de sa vente : le micro-BIC se déclare en créances acquises
	 * (BOI-BIC-DECLA-10-10-20 § 10), et une vente mêlée ne passe à l'encaissement que pour sa part agricole.
	 *
	 * @param array $deposits Des acomptes lus ailleurs à leur réception puis repris à leur facture, chacun son `eOperation`
	 *   avec son `hash` (`addDeposits()`)
	 */
	public static function getLines(\Collection $cFinancialYear, array $deposits = []): array {

		$reading = new self();
		$reading->read();
		$reading->readUnpaid($cFinancialYear);

		$isAsked = fn(array $line) => $cFinancialYear->contains(fn(\financialYear\FinancialYear $eFinancialYear) => $eFinancialYear->is($line['eFinancialYear']));

		$lines = $reading->lines;

		foreach(['added', 'replaced', 'toCheck', 'toCheckPaid', 'unproven', 'grants', 'uncounted', 'ancillaryPaid'] as $kind) {
			$lines[$kind] = array_values(array_filter($lines[$kind], $isAsked));
		}

		$lines['toCheckCounted'] = self::getCountedWithVat($lines['added']);
		$lines['added'] = self::addDeposits($lines['added'], $lines['hashes'], $deposits);

		return $lines;

	}

	/** Une ligne par règlement, de la même forme que `toCheck`. Sans TVA, le montant compté est juste et rien n'est à vérifier. */
	private static function getCountedWithVat(array $added): array {

		$counted = [];

		foreach($added as $line) {

			if($line['rate'] !== self::RATE_NONE) {
				continue;
			}

			$id = $line['eOperation']['id'];

			$counted[$id] ??= array_intersect_key($line, ['eFinancialYear' => TRUE, 'date' => TRUE, 'eOperation' => TRUE]) + ['amount' => 0.0];
			$counted[$id]['amount'] = round($counted[$id]['amount'] + $line['amount'], 2);

		}

		return array_values(array_filter($counted, fn(array $line) => $line['amount'] !== 0.0));

	}

	/**
	 * Les créances de clients à la fin d'un exercice, une par compte et par tiers, avec le hors taxes que leur règlement
	 * comptera en recettes. `isUnknown` dit qu'une part de ce hors taxes n'est pas connue, `toCheck` ce que leur règlement
	 * laissera à vérifier, hors des recettes.
	 *
	 * @return list<array{accountLabel: string, thirdPartyId: ?int, amount: float, ht: float, isUnknown: bool, toCheck: float}>
	 */
	public static function getReceivables(\financialYear\FinancialYear $eFinancialYear): array {
		return self::getBalances($eFinancialYear)['receivables'];
	}

	/**
	 * Les créances de clients à la fin d'un exercice (`getReceivables()`), et par compte ce qui n'y a rien soldé à cette date :
	 * avances, trop-perçus et règlements sans vente. Le solde du compte est leur différence. Un écart vient de ce qui n'est pas lu,
	 * comme un à-nouveau qui ne reprend pas la clôture d'avant.
	 *
	 * @return array{receivables: list<array>, credits: array<string, float>}
	 */
	public static function getBalances(\financialYear\FinancialYear $eFinancialYear): array {

		$reading = new self();
		$reading->read();

		return [
			'receivables' => $reading->getReceivablesAt($eFinancialYear['endDate']),
			'credits' => $reading->getCreditsAt($eFinancialYear['endDate']),
		];

	}

	private function getReceivablesAt(string $date): array {

		$receivables = [];

		foreach($this->receivables as $id => $receivable) {

			if($receivable['isAdvance']) {
				continue;
			}

			[$amount, $lines] = $this->getStateAt($id, $date);

			$key = $receivable['accountLabel'].'-'.($receivable['thirdPartyId'] ?? 0);

			$receivables[$key] ??= [
				'accountLabel' => $receivable['accountLabel'],
				'thirdPartyId' => $receivable['thirdPartyId'],
				'amount' => 0.0,
				'ht' => 0.0,
				'isUnknown' => FALSE,
				'toCheck' => 0.0,
			];

			$toCheck = $lines[self::TO_CHECK] ?? 0.0;

			$receivables[$key]['amount'] = round($receivables[$key]['amount'] + $amount, 2);
			$receivables[$key]['ht'] = round($receivables[$key]['ht'] + array_sum($lines) - $toCheck, 2);
			$receivables[$key]['isUnknown'] = ($receivables[$key]['isUnknown'] or round(($lines[self::UNKNOWN_SALE] ?? 0.0) + ($lines[self::UNKNOWN_VAT] ?? 0.0), 2) !== 0.0);
			$receivables[$key]['toCheck'] = round($receivables[$key]['toCheck'] + $toCheck, 2);

		}

		return array_values(array_filter($receivables, fn(array $receivable) => $receivable['amount'] !== 0.0));

	}

	private function getCreditsAt(string $date): array {

		if($this->credits === []) {
			return [];
		}

		// Un livre des recettes oublie ce qui le précède (`forgetBefore()`)
		$startDate = max(['', ...array_column(array_filter($this->getPeriods(), fn(array $period) => ($period['isReset'] and $period['startDate'] <= $date)), 'startDate')]);

		$credits = [];

		foreach($this->credits as $credit) {

			$accountLabel = (string)$credit['eOperation']['accountLabel'];

			if(
				$credit['date'] < $startDate or $credit['date'] > $date or
				in_array($credit['type'], [self::CREDIT_REFUND, self::CREDIT_SUPPLIER], TRUE) or self::isAdvance($accountLabel)
			) {
				continue;
			}

			$used = array_sum(array_column(array_filter($credit['uses'], fn(array $use) => $use['date'] <= $date), 'amount'));

			$credits[$accountLabel] = round(($credits[$accountLabel] ?? 0.0) + $credit['amount'] - $used, 2);

		}

		return array_filter($credits, fn(float $amount) => $amount !== 0.0);

	}

	/**
	 * Un acompte lu ailleurs n'entre que si son groupe n'est pas lu ici, dans un sens comme dans l'autre : l'avance d'un
	 * groupe lu compte déjà à sa réception, et sa facture pour le seul solde. Un même virement peut régler un acompte et
	 * une autre facture : son groupe reste donc entier ici, et c'est la ligne lue ailleurs qui tombe.
	 */
	private static function addDeposits(array $added, array $hashes, array $deposits): array {

		foreach($deposits as $deposit) {
			if(in_array($deposit['eOperation']['hash'], $hashes, TRUE) === FALSE) {
				$added[] = $deposit + ['rate' => self::RATE_EXACT, 'carried' => 0.0];
			}
		}

		return $added;

	}

	private function read(): void {

		$this->cFinancialYear = \financialYear\FinancialYearLib::getAll()
			->find(indexByKey: 'id')
			->sort(['startDate' => SORT_ASC]);

		$cOperationThirdParty = $this->getThirdPartyOperations();

		// La plupart des structures en trésorerie n'ont ni compte de client, ni port refacturé, ni avoir : rien d'autre ne se lit pour elles
		if($cOperationThirdParty->empty()) {
			return;
		}

		// Une aide payée au produit et un 467 ne se lisent qu'à côté d'un client ou d'une aide portée à un compte de tiers
		$isGrant = fn(Operation $eOperation) => \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], (string)\account\AccountSetting::PRODUCT_SUBVENTION_ACCOUNT_CLASS);
		$keysGrant = [];

		foreach($cOperationThirdParty as $eOperation) {
			if($isGrant($eOperation)) {
				$keysGrant[self::getGroupKey($eOperation)] = TRUE;
			}
		}

		if($cOperationThirdParty->contains(fn(Operation $eOperation) => (
			$isGrant($eOperation) === FALSE and
			(\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::OTHER_DEBTOR_CLASS) === FALSE or isset($keysGrant[self::getGroupKey($eOperation)]))
		)) === FALSE) {
			return;
		}

		$cOperationOther = self::getOtherOperations($cOperationThirdParty);

		$this->categories = IncomeBookLib::getCategoriesByClass($this->cFinancialYear);

		$groups = [];
		$openings = [];

		foreach($cOperationThirdParty as $eOperation) {
			if($eOperation['isOpening'] and self::isCustomer($eOperation['accountLabel'])) {
				$this->openedAmounts[$eOperation['financialYear']['id']][$eOperation['accountLabel']] = round(($this->openedAmounts[$eOperation['financialYear']['id']][$eOperation['accountLabel']] ?? 0.0) + $eOperation->getSignedAmount(), 2);
			}

			if($eOperation['isOpening'] === FALSE) {
				$groups[self::getGroupKey($eOperation)][] = $eOperation;
			} else if($this->isFollowing($eOperation['financialYear']) === FALSE) {
				$openings[$eOperation['financialYear']['id']][] = $eOperation;
			}
		}

		foreach($cOperationOther as $eOperation) {
			$groups[$eOperation['hash']][] = $eOperation;
		}

		$this->joinSplitSales($groups);

		self::nameCustomers($groups, $openings);

		$walletAmounts = self::getWalletAmounts($groups);
		$reversals = $this->getAccrualReversals($groups);
		$corrections = $this->getAccrualCorrections($groups, $reversals);

		foreach($openings as $operations) {
			$this->readOpenings($operations);
		}

		foreach($groups as $hash => $operations) {

			usort($operations, fn(Operation $eOperation1, Operation $eOperation2) => $eOperation1['id'] <=> $eOperation2['id']);

			if(array_any($operations, fn(Operation $eOperation) => self::isCustomer($eOperation['accountLabel']))) {

				$letter = substr((string)$operations[0]['hash'], -1);

				if($letter === JournalSetting::HASH_LETTER_RETAINED) {
					$this->readReversals($operations);
				} else if(in_array($letter, self::HASH_LETTERS_EXCLUDED, TRUE)) {
					$this->readAccruals($operations, $reversals);
				} else if(in_array($hash, $corrections, TRUE)) {
					$this->lines['hashes'][] = $hash;
					$this->addReplaced(array_filter($operations, fn(Operation $eOperation) => self::getNature($eOperation['accountLabel']) === self::NATURE_SALE));
				} else {
					array_push($this->lines['hashes'], ...array_unique(array_map(self::getGroupKey(...), $operations)));
					$this->readGroup($operations, $walletAmounts[$hash] ?? 0.0);
				}

			} else {
				$this->readShippingPaidOnTheSpot($operations);
			}

		}

		$this->readGivenBack();
		$this->readLetterings($cOperationThirdParty);
		$this->settle();
		$this->checkCredits();
		$this->checkAdvances();
		$this->checkExtinguished();
		$this->readGrants($cOperationThirdParty, $groups);
		$this->readUncounted($cOperationThirdParty, $groups);

	}

	/** Une écriture sans empreinte, d'avant le regroupement par pièce, est seule dans son groupe. */
	private static function getGroupKey(Operation $eOperation): string {
		return $eOperation['hash'] ?? 'id-'.$eOperation['id'];
	}

	/**
	 * Un cabinet écrit parfois une vente en deux écritures du même jour, le débit du client dans l'une et le reste dans l'autre.
	 * La seule écriture du jour qui a exactement son montant, sans compte de client, se lit avec lui. Aucune ou plusieurs : rien
	 * ne dit laquelle, et ce que le client paiera reste à vérifier. La banque seule ne dit pas une vente : ce qu'elle a payé ce
	 * jour-là peut l'être à n'importe qui.
	 */
	private function joinSplitSales(array &$groups): void {

		$isRead = fn(Operation $eOperation) => in_array(substr((string)$eOperation['hash'], -1), self::HASH_LETTERS_EXCLUDED, TRUE) === FALSE;
		$getKey = fn(string $date, float $amount) => $date.'-'.number_format($amount, 2, '.', '');

		$split = [];
		$dates = [];

		foreach($groups as $hash => $operations) {

			$eOperation = $operations[0];

			if(
				count($operations) === 1 and
				$eOperation['type'] === Operation::DEBIT and
				self::isCustomer($eOperation['accountLabel']) and
				self::isAdvance($eOperation['accountLabel']) === FALSE and
				$isRead($eOperation)
			) {
				$split[$getKey($eOperation['date'], $eOperation['amount'])][] = $hash;
				$dates[$eOperation['date']] = $eOperation['date'];
			}

		}

		if($split === []) {
			return;
		}

		$cOperation = Operation::model()
			->select(self::getSelection())
			->whereFinancialYear('IN', $this->cFinancialYear)
			->whereDate('IN', array_values($dates))
			->whereIsOpening(FALSE)
			->getCollection();

		$groupsSameDay = [];

		foreach($cOperation as $eOperation) {
			$groupsSameDay[self::getGroupKey($eOperation)][] = $eOperation;
		}

		$candidates = [];

		foreach($groupsSameDay as $hash => $operations) {

			if(
				$isRead($operations[0]) and
				array_any($operations, fn(Operation $eOperation) => \account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], [...self::CUSTOMER_CLASSES, ...self::GRANT_CLASSES])) === FALSE and
				array_all($operations, fn(Operation $eOperation) => self::getNature($eOperation['accountLabel']) === self::NATURE_TREASURY) === FALSE
			) {
				$candidates[$getKey($operations[0]['date'], -array_sum(array_map(fn(Operation $eOperation) => $eOperation->getSignedAmount(), $operations)))][] = $hash;
			}

		}

		foreach($split as $key => $hashes) {

			if(count($hashes) !== 1 or count($candidates[$key] ?? []) !== 1) {
				continue;
			}

			$groups[$hashes[0]] = [...$groups[$hashes[0]], ...$groupsSameDay[$candidates[$key][0]]];
			unset($groups[$candidates[$key][0]]);

		}

	}

	/**
	 * Les lignes de clients, d'aides, à recevoir ou en produit, et de port refacturé, à-nouveaux compris, et la TVA en attente que l'ouverture
	 * reporte. Le port rendu au client se cherche par le débit de sa vente : par le sien, tous les transports payés viendraient.
	 */
	private function getThirdPartyOperations(): \Collection {

		$isThirdParty = self::getThirdPartyCondition();
		$isPendingVat = ThirdPartyBalanceLib::getClassesCondition([\account\AccountSetting::VAT_CHARGES_TO_COLLECT_CLASS, \account\AccountSetting::VAT_SELL_PENDING_CLASS]);

		return Operation::model()
			->select(self::getSelection())
			->whereFinancialYear('IN', $this->cFinancialYear)
			->or(
				fn() => $this->where($isThirdParty),
				fn() => $this->whereIsOpening(TRUE)->where($isPendingVat)
			)
			->sort(['date' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection();

	}

	private static function getThirdPartyCondition(): string {

		$isThirdParty = ThirdPartyBalanceLib::getClassesCondition([...self::CUSTOMER_CLASSES, ...self::GRANT_THIRD_CLASSES, (string)\account\AccountSetting::PRODUCT_SUBVENTION_ACCOUNT_CLASS]);
		$isShipping = '(type = '.Operation::model()->format(Operation::CREDIT).' AND '.ThirdPartyBalanceLib::getClassesCondition(self::SHIPPING_CLASSES).')';

		$isReturned = '(type = '.Operation::model()->format(Operation::DEBIT).' AND '.ThirdPartyBalanceLib::getClassesCondition([IncomeBookLib::SALES_CLASS]).')';

		return '('.$isThirdParty.' OR '.$isShipping.' OR '.$isReturned.')';

	}

	/** Les autres lignes de leurs groupes. */
	private static function getOtherOperations(\Collection $cOperationThirdParty): \Collection {

		$hashes = array_values(array_unique(array_filter($cOperationThirdParty
			->find(fn(Operation $eOperation) => $eOperation['isOpening'] === FALSE)
			->getColumn('hash'))));

		if($hashes === []) {
			return new \Collection();
		}

		return Operation::model()
			->select(self::getSelection())
			->whereHash('IN', $hashes)
			->whereIsOpening(FALSE)
			->where('NOT '.self::getThirdPartyCondition())
			->getCollection();

	}

	private static function getSelection(): array {
		return [
			'id', 'financialYear', 'hash', 'date', 'isOpening', 'accountNumber', 'accountLabel', 'type', 'amount', 'vatRate',
			'lettering', 'document', 'description', 'thirdParty', 'paymentMethod', 'journalCode',
			'isCashGap' => new \Sql(IncomeBookLib::getCashGapSql(), 'bool'),
		];
	}

	/**
	 * Ce que la cagnotte d'un client a écrit dans chaque groupe : tout ce qui passe par son compte, ou la seule part du
	 * trop-perçu quand le règlement paie aussi une vente ou une avance. Elle compte quand elle paie une vente, jamais quand elle
	 * se recharge (décidé le 2026-11-28 pour le livre des recettes) : cette somme se lit comme un moyen de paiement.
	 *
	 * Elle se reconnaît à son origine, jamais à son compte, que chaque structure choisit et qui peut être le 4191 des avances :
	 * seuls les groupes qui ont ce 4191, ou un client en face d'un compte de tiers inconnu, se cherchent. L'empreinte est chez
	 * la cagnotte pour une vente qu'elle paie et un solde ajusté, chez le règlement pour une recharge et un remboursement en
	 * caisse ou en banque, et chez le règlement d'une vente ou d'une facture dont le trop-perçu est versé en cagnotte. Une
	 * recharge saisie à la main ou venue d'un FEC n'a pas d'origine, et compte comme une avance.
	 *
	 * @return array<string, float> par empreinte
	 */
	private static function getWalletAmounts(array $groups): array {

		$hashes = array_keys(array_filter($groups, fn(array $operations) => (
			array_any($operations, fn(Operation $eOperation) => self::isAdvance($eOperation['accountLabel'])) or
			(
				array_any($operations, fn(Operation $eOperation) => self::isCustomer($eOperation['accountLabel'])) and
				array_any($operations, fn(Operation $eOperation) => self::isUnknownThirdParty($eOperation['accountLabel']))
			)
		)));

		if($hashes === []) {
			return [];
		}

		$eStructure = \structure\Structure::getConnected();

		$amounts = [];

		$getPayments = fn(string $property) => \payment\Payment::model()
			->select(['id', 'status', 'amountIncludingVat'])
			->delegateCollection($property, 'id');

		$cPayment = \payment\Payment::model()
			->select([
				'id', 'source', 'methodWallet', 'accountingHash',
				'sale' => ['overpaidAllocation', 'overpaidAllocationAmount', 'priceIncludingVat', 'cPayment' => $getPayments('sale')],
				'invoice' => ['overpaidAllocation', 'overpaidAllocationAmount', 'netPriceIncludingVat', 'cPayment' => $getPayments('invoice')],
			])
			->whereStructure($eStructure)
			->whereAccountingHash('IN', $hashes)
			->getCollection();

		foreach($cPayment as $ePayment) {

			$amount = ($ePayment['source'] === \payment\Payment::WALLET or $ePayment['methodWallet']->notEmpty()) ? INF : self::getOverpaidToWallet($ePayment);

			if($amount > 0.0) {
				$amounts[$ePayment['accountingHash']] = ($amounts[$ePayment['accountingHash']] ?? 0.0) + $amount;
			}

		}

		$walletHashes = \payment\Wallet::model()
			->whereStructure($eStructure)
			->whereAccountingHash('IN', $hashes)
			->getColumn('accountingHash');

		return array_fill_keys($walletHashes, INF) + $amounts;

	}

	/** Ce que ce règlement a versé à la cagnotte du trop-perçu de sa pièce, ou ce qu'il en a rendu. */
	private static function getOverpaidToWallet(\payment\Payment $ePayment): float {

		$eDocument = in_array($ePayment['source'], [\payment\Payment::SALE, \payment\Payment::INVOICE], TRUE) ? $ePayment[$ePayment['source']] : new \selling\Sale();

		if($eDocument->empty() or $eDocument['overpaidAllocation'] !== \selling\Sale::WALLET) {
			return 0.0;
		}

		$allocated = \payment\OverpaidLib::getAllocatedByPayment($eDocument, $eDocument['cPayment']);
		$refunded = \payment\OverpaidLib::getRefundedByPayment($eDocument, $eDocument['cPayment']);

		return $allocated[$ePayment['id']] ?? $refunded[$ePayment['id']] ?? 0.0;

	}

	/**
	 * Ce que la cagnotte prend de chaque ligne du groupe. Son compte peut être celui de l'avance que le même règlement paie :
	 * la ligne qui a exactement son montant est la sienne.
	 *
	 * @return array<int, float> par écriture
	 */
	private static function getWalletShares(array $operations, float $left): array {

		$operations = array_filter($operations, fn(Operation $eOperation) => (self::isAdvance($eOperation['accountLabel']) or self::isUnknownThirdParty($eOperation['accountLabel'])));

		usort($operations, fn(Operation $eOperation1, Operation $eOperation2) => ($eOperation2['amount'] === $left) <=> ($eOperation1['amount'] === $left));

		$shares = [];

		foreach($operations as $eOperation) {
			$shares[$eOperation['id']] = min($eOperation['amount'], $left);
			$left = round($left - $shares[$eOperation['id']], 2);
		}

		return $shares;

	}

	private static function isCustomer(string $accountLabel): bool {
		return \account\AccountLabelLib::isFromClasses($accountLabel, self::CUSTOMER_CLASSES);
	}

	private static function isAdvance(string $accountLabel): bool {
		return \account\AccountLabelLib::isFromClass($accountLabel, \account\AccountSetting::THIRD_ACCOUNT_RECEIVED_DEPOSIT_CLASS);
	}

	private static function isUnknownThirdParty(string $accountLabel): bool {
		return ($accountLabel[0] === '4' and self::getNature($accountLabel) === self::NATURE_OTHER);
	}

	/** Le compte mêle-t-il plusieurs clients ? Un compte propre à un client, comme le 411DUPONT d'un cabinet, le nomme. */
	private static function isCollective(Operation $eOperation): bool {

		return ($eOperation['eThirdPartyCustomer']->empty() and self::isCollectiveAccount($eOperation['accountLabel']));

	}

	private static function isCollectiveAccount(string $accountLabel): bool {
		return in_array(rtrim($accountLabel, '0'), self::COLLECTIVE_CLASSES, TRUE);
	}

	/** Le compte qui mêle plusieurs clients, sans dire lequel. */
	private static function getMixedKey(Operation $eOperation): string {
		return self::getSide($eOperation['accountLabel']).ThirdPartyBalanceLib::getKey($eOperation, new \thirdParty\ThirdParty());
	}

	/** Rien ne nomme-t-il ce crédit, sur un compte qui mêle plusieurs clients ? Une avance ne se solde qu'avec sa reprise. */
	private static function isUnnamed(array $credit): bool {
		return ($credit['customer']['thirdParty'] === NULL and self::isCollective($credit['eOperation']) and self::isAdvance($credit['eOperation']['accountLabel']) === FALSE);
	}

	/**
	 * De quel client est chaque écriture, lu ici une fois pour toutes avant de rien rapprocher : celui de sa ligne, sinon le seul
	 * que nomment les autres lignes du groupe, sinon aucun. Le FEC d'un cabinet le porte souvent sur la vente ou sur la banque, et
	 * laisse vide la ligne du client. Deux noms sur ces autres lignes ne désignent personne.
	 *
	 * Un nom lu hors de sa ligne, et qui n'a aucune vente de tout le journal, est celui qui paie (`eThirdPartyPayer`) : sa vente
	 * est peut-être de celles que rien ne nomme, jamais celle d'un autre client. Seules les lignes de `NAMING_CLASSES` et du
	 * client disent qui paie. Celui que nomme un autre compte est un intermédiaire, un transporteur ou un associé, sauf s'il a une
	 * vente ou si une ligne de client le nomme. La TVA suit la ligne qu'elle accompagne : seule, elle ne désigne personne.
	 */
	private static function nameCustomers(array $groups, array $openings): void {

		$groups = [...array_values($openings), ...array_values($groups)];

		$sellings = [];
		$customers = [];
		$payers = [];
		$taxed = [];
		$others = [];

		foreach($groups as $operations) {

			$natures = array_map(fn(Operation $eOperation) => self::getNature($eOperation['accountLabel']), $operations);

			if(in_array(self::NATURE_CUSTOMER, $natures, TRUE) === FALSE) {
				continue;
			}

			$isPaid = ($operations[0]['isOpening'] === FALSE and in_array(self::NATURE_TREASURY, $natures, TRUE));

			foreach($operations as $position => $eOperation) {

				$eThirdParty = $eOperation['thirdParty'];

				if($eThirdParty->empty()) {
					continue;
				}

				if(
					($natures[$position] === self::NATURE_SALE and $eOperation['type'] === Operation::CREDIT) or
					($natures[$position] === self::NATURE_CUSTOMER and $eOperation['type'] === Operation::DEBIT and $isPaid === FALSE)
				) {
					$sellings[$eThirdParty['id']] = TRUE;
				}

				if($natures[$position] === self::NATURE_CUSTOMER) {
					$customers[$eThirdParty['id']] = TRUE;
				} else if(self::isNaming($eOperation)) {
					$payers[$eThirdParty['id']] = TRUE;
				} else if(in_array($natures[$position], [self::NATURE_COLLECTED_VAT, self::NATURE_DEDUCTIBLE_VAT], TRUE)) {
					$taxed[$eThirdParty['id']] = TRUE;
				} else {
					$others[$eThirdParty['id']] = TRUE;
				}

			}

		}

		$others = array_diff_key($others + array_diff_key($taxed, $payers), $sellings, $customers);

		foreach($groups as $operations) {

			$eThirdPartyOther = self::getOnlyThirdParty($operations);

			if($eThirdPartyOther->notEmpty() and isset($others[$eThirdPartyOther['id']])) {
				$eThirdPartyOther = new \thirdParty\ThirdParty();
			}

			$isCustomer = ($eThirdPartyOther->notEmpty() and isset($sellings[$eThirdPartyOther['id']]));

			foreach($operations as $eOperation) {
				$eOperation['eThirdPartyPayer'] = $eOperation['thirdParty']->empty() ? $eThirdPartyOther : $eOperation['thirdParty'];
				$eOperation['eThirdPartyCustomer'] = ($eOperation['thirdParty']->empty() and $isCustomer === FALSE) ? new \thirdParty\ThirdParty() : $eOperation['eThirdPartyPayer'];
			}

		}

	}

	private static function isNaming(Operation $eOperation): bool {
		return (self::isCustomer($eOperation['accountLabel']) or \account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], self::NAMING_CLASSES));
	}

	/** Celui que nomment les lignes d'un groupe, s'il est seul. Les lignes d'une ouverture sont chacune à son client. */
	private static function getOnlyThirdParty(array $operations): \thirdParty\ThirdParty {

		$thirdParties = [];

		foreach($operations as $eOperation) {
			if($eOperation['isOpening'] === FALSE and $eOperation['thirdParty']->notEmpty()) {
				$thirdParties[$eOperation['thirdParty']['id']] = $eOperation['thirdParty'];
			}
		}

		return (count($thirdParties) === 1) ? reset($thirdParties) : new \thirdParty\ThirdParty();

	}

	private static function getThirdPartyKey(Operation $eOperation): ?string {
		return $eOperation['eThirdPartyPayer']->empty() ? NULL : self::getSide($eOperation['accountLabel']).ThirdPartyBalanceLib::getKey($eOperation, $eOperation['eThirdPartyPayer']);
	}

	/** Une avance ne se solde qu'avec sa reprise, au même compte : elle a ses propres clés. */
	private static function getSide(string $accountLabel): string {
		return self::isAdvance($accountLabel) ? 'advance-' : 'debt-';
	}

	/** Les clés sous lesquelles un client se retrouve : son tiers, et le compte qui n'est qu'à lui. */
	private static function getCustomerKeys(Operation $eOperation): array {

		$side = self::getSide($eOperation['accountLabel']);
		$keys = [$side.ThirdPartyBalanceLib::getKey($eOperation, $eOperation['eThirdPartyCustomer'])];

		if(self::isCollectiveAccount($eOperation['accountLabel']) === FALSE) {
			$keys[] = $side.ThirdPartyBalanceLib::getKey($eOperation, new \thirdParty\ThirdParty());
		}

		return array_values(array_unique($keys));

	}

	/**
	 * Ce qui dit de quel client est une ligne : ses clés, et celles qui n'en désignent qu'un, le tiers et le compte qui n'est qu'à
	 * lui.
	 *
	 * @return array{keys: list<string>, sureKeys: list<string>, thirdParty: ?string}
	 */
	private static function getCustomer(Operation $eOperation): array {

		$keys = self::getCustomerKeys($eOperation);

		return [
			'keys' => $keys,
			'sureKeys' => self::isCollective($eOperation) ? array_filter([self::getThirdPartyKey($eOperation)]) : $keys,
			'thirdParty' => self::getThirdPartyKey($eOperation),
		];

	}

	private static function isSameCustomer(array $customer1, array $customer2): bool {
		return (array_intersect($customer1['sureKeys'], $customer2['sureKeys']) !== []);
	}

	/** Deux tiers différents sont nommés. Un compte collectif où il en manque un ne dit ni l'un ni l'autre. */
	private static function isOtherCustomer(array $customer1, array $customer2): bool {
		return ($customer1['thirdParty'] !== NULL and $customer2['thirdParty'] !== NULL and self::isSameCustomer($customer1, $customer2) === FALSE);
	}

	/** La pièce, chez son client et, quand sa ligne ne le nomme pas, sur le compte. */
	private static function getDocumentKeys(Operation $eOperation): array {

		if($eOperation['document'] === NULL or $eOperation['document'] === '') {
			return [];
		}

		$keys = [self::getCustomerKeys($eOperation)[0]];

		if($eOperation['thirdParty']->empty()) {
			$keys[] = self::getSide($eOperation['accountLabel']).ThirdPartyBalanceLib::getKey($eOperation, $eOperation['thirdParty']);
		}

		return array_map(fn(string $key) => $key.'-'.$eOperation['document'], array_unique($keys));

	}

	private static function getLetteringKey(Operation $eOperation): ?string {

		if($eOperation['lettering'] === NULL) {
			return NULL;
		}

		return LetteringLib::getGroupKey($eOperation['financialYear']['id'], $eOperation['lettering'], $eOperation['accountLabel'], $eOperation['thirdParty']->empty() ? NULL : $eOperation['thirdParty']['id']);

	}

	private static function getNature(string $accountLabel): string {

		if(self::isCustomer($accountLabel)) {
			return self::NATURE_CUSTOMER;
		}

		$classes = [
			self::NATURE_LOSS => self::LOSS_CLASSES,
			self::NATURE_NEUTRAL => self::NEUTRAL_CLASSES,
			self::NATURE_SALE => [(string)\account\AccountSetting::PRODUCT_ACCOUNT_CLASS],
			// Avant la TVA collectée, dont le 4458 couvre aussi les attentes d'un achat
			self::NATURE_DEDUCTIBLE_VAT => self::DEDUCTIBLE_VAT_CLASSES,
			self::NATURE_COLLECTED_VAT => self::COLLECTED_VAT_CLASSES,
			self::NATURE_TREASURY => ['5'],
			self::NATURE_COMPENSATION => self::COMPENSATION_CLASSES,
			self::NATURE_COMMISSION => self::COMMISSION_CLASSES,
		];

		return array_find_key($classes, fn(array $prefixes) => \account\AccountLabelLib::isFromClasses($accountLabel, $prefixes)) ?? self::NATURE_OTHER;

	}

	/**
	 * Une compensation, un compte courant ou le compte de l'exploitant ne disent un encaissement que seuls en face du client,
	 * à un écart de règlement ou une remise près. Avec un compte de bilan ou un autre compte de charge ou de produit,
	 * l'écriture en régularise plusieurs à la fois, et rien ne dit laquelle a été payée.
	 */
	private static function isCompensation(array $operations): bool {

		return array_all($operations, fn(Operation $eOperation) => (
			\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], [...self::COMPENSATION_CLASSES, ...self::GAP_CLASSES]) or
			in_array($eOperation['accountLabel'][0], ['1', '2', '3', '6', '7'], TRUE) === FALSE
		));

	}

	private static function hasReceived(array $operations): bool {
		return array_any($operations, fn(Operation $eOperation) => $eOperation['type'] === Operation::DEBIT and self::getNature($eOperation['accountLabel']) === self::NATURE_TREASURY);
	}

	/**
	 * Ce que l'écriture éteint par compensation, entre deux personnes qui se doivent l'une à l'autre (`COMPENSATION_CLASSES`).
	 * Un fournisseur nommé ne compense donc que le client de son nom, ou celui que rien ne nomme : ils passent les premiers.
	 *
	 * Quand la banque ou la caisse a reçu de l'argent, le client a payé en entier, quel que soit le nom du
	 * fournisseur : il a retenu sa facture, un intermédiaire a retenu ses frais, qui ne se retranchent pas (BOI-BA-REG-10-20-10
	 * § 100), ou l'écriture réunit deux mouvements.
	 */
	private static function getCompensation(array $operations, float $compensation, array &$credits): float {

		if(self::isCompensation(array_filter($operations, fn(Operation $eOperation) => self::isCustomer($eOperation['accountLabel']) === FALSE)) === FALSE) {
			return 0.0;
		}

		$suppliers = [];

		foreach($operations as $eOperation) {
			if($eOperation['thirdParty']->notEmpty() and \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASS)) {
				$suppliers[$eOperation['thirdParty']['id']] = ($suppliers[$eOperation['thirdParty']['id']] ?? 0.0) + $eOperation->getSignedAmount();
			}
		}

		if($suppliers === [] or self::hasReceived($operations)) {
			return max($compensation, 0.0);
		}

		// Ce que l'écriture crédite à chaque client nommé, et sous la clé 0 à ceux que rien ne nomme
		$customers = [];

		foreach($credits as $credit) {
			$id = $credit['eOperation']['eThirdPartyCustomer']->empty() ? 0 : $credit['eOperation']['eThirdPartyCustomer']['id'];
			$customers[$id] = ($customers[$id] ?? 0.0) + $credit['left'];
		}

		$apart = array_sum(array_map(fn(int $id, float $amount) => max($amount - ($customers[$id] ?? 0.0), 0.0), array_keys($suppliers), $suppliers));
		$compensation -= max($apart - ($customers[0] ?? 0.0), 0.0);

		$isApart = fn(array $credit) => ($credit['eOperation']['eThirdPartyCustomer']->notEmpty() and isset($suppliers[$credit['eOperation']['eThirdPartyCustomer']['id']]) === FALSE);

		usort($credits, fn(array $credit1, array $credit2) => $isApart($credit1) <=> $isApart($credit2));

		return max(round($compensation, 2), 0.0);

	}

	/**
	 * Ce que l'exploitant ou l'associé a reçu des clients dans l'écriture d'une vente, une fois cette vente payée : le produit dit qu'il a
	 * encaissé pour la structure. Avec la banque ou la caisse, son compte peut n'être qu'un retrait, et avec un autre compte, l'écriture en
	 * régularise plusieurs à la fois (`isCompensation()`).
	 */
	private function getOwnerReceipt(array $operations, array $amounts, array $payment): float {

		$others = array_filter($operations, fn(Operation $eOperation) => (
			self::isCustomer($eOperation['accountLabel']) === FALSE and
			$this->isRetainedSale($eOperation) === FALSE and
			self::getNature($eOperation['accountLabel']) !== self::NATURE_COLLECTED_VAT
		));

		if(
			array_any($operations, $this->isRetainedSale(...)) === FALSE or
			array_all($others, fn(Operation $eOperation) => \account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], [...self::OWNER_CLASSES, ...self::GAP_CLASSES])) === FALSE
		) {
			return 0.0;
		}

		return max(round($amounts['owner'] - $amounts['ownerPaid'] - $payment['received'], 2), 0.0);

	}

	/** Une vente agricole que le seuil du micro-BA retient : une aide, un autre produit ou une remise ne disent pas qu'un client a payé. */
	private function isRetainedSale(Operation $eOperation): bool {

		return (
			$eOperation['type'] === Operation::CREDIT and
			\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], IncomeBookLib::SALES_CLASS) and
			\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], self::GAP_CLASSES) === FALSE and
			\overview\ThresholdLib::isMicroBaRetained($eOperation['accountLabel'], $this->cFinancialYear[$eOperation['financialYear']['id']]->isAgriculturalPlan()) !== FALSE and
			$this->isCollected($eOperation['financialYear'], $eOperation['accountNumber'])
		);

	}

	private function getAccountKey(Operation $eOperation, bool $isIntermediated = FALSE): string {

		$key = implode('-', [$eOperation['financialYear']['id'], $eOperation['accountNumber'], $eOperation['accountLabel'], $eOperation['vatRate'], (int)$isIntermediated]);

		$this->accounts[$key] ??= [
			'accountNumber' => $eOperation['accountNumber'],
			'accountLabel' => $eOperation['accountLabel'],
			'vatRate' => $eOperation['vatRate'],
			'isCollected' => $this->isCollected($eOperation['financialYear'], $eOperation['accountNumber']),
			'isIntermediated' => $isIntermediated,
		];

		return $key;

	}

	private function isCollected(\financialYear\FinancialYear $eFinancialYear, string $accountNumber): bool {
		return ($this->categories[$eFinancialYear['id']][$accountNumber] ?? \financialYear\Income::AGRICULTURAL) === \financialYear\Income::AGRICULTURAL;
	}

	/**
	 * Un groupe d'écritures avec un compte de client. Ce qui en sort (les crédits du client et les ventes du groupe) se
	 * rapproche de ce qui y entre, dans cet ordre : la créance née dans le groupe, l'avoir, l'argent reçu, la perte, un autre
	 * compte de client. Ce qui reste a une contrepartie qui ne dit pas si la somme a été reçue.
	 */
	private function readGroup(array $operations, float $walletAmount): void {

		['debits' => $debits, 'credits' => $credits, 'sale' => $sale, 'returned' => $returned, 'replaced' => $replaced, 'amounts' => $amounts, 'charges' => $charges, 'isAlone' => $isAlone, 'hasOther' => $hasOther] = $this->sumGroup($operations, self::getWalletShares($operations, $walletAmount));

		$hasNetAdvance = self::hasNetAdvance($debits, $sale, $returned, $amounts);

		$eOperationCustomer = array_find($operations, fn(Operation $eOperation) => self::isCustomer($eOperation['accountLabel']));

		if($amounts['retained'] > 0.0) {
			$this->addRetention($eOperationCustomer, self::getCommission($amounts, $hasOther) * $amounts['retained'] / $amounts['commission']);
		}

		if($amounts['retainedGivenBack'] > 0.0 and $returned['lines'] !== []) {
			$this->addRetention($eOperationCustomer, -$amounts['retainedGivenBack'] - ($hasOther ? 0.0 : $amounts['vatGivenBack'] * $amounts['retainedGivenBack'] / $amounts['commissionGivenBack']));
		}

		// Sa TVA est souvent rendue au compte de déduction, comme celle de la dépense
		$shipping = self::getShipping($operations);

		if($shipping > 0.0) {
			$this->addShipping($sale, $shipping, $amounts['vatGivenBack']);
			$amounts['charged'] -= $shipping;
			$amounts['commissionGivenBack'] -= $shipping;
			$amounts['vatGivenBack'] = 0.0;
		} else if($shipping < 0.0) {
			$this->addShipping($returned, -$shipping, $amounts['vatPaid']);
			$amounts['commission'] += $shipping;
			$amounts['vatPaid'] = 0.0;
		}

		self::offsetAdvances($credits, $debits);
		$returnedToCheck = self::separateReturned($sale, $returned, $debits, $credits, $amounts, $hasOther);

		$amounts['loss'] = max($amounts['loss'], 0.0);

		// Une perte rend la TVA de la vente, sans avoir : cette TVA est perdue avec elle
		if($returned['lines'] === [] and $amounts['loss'] > 0.0) {
			$amounts['loss'] += $returned['left'];
			$returned['left'] = 0.0;
		}

		// Un reclassement de produit à produit ne vend rien : ses lignes restent aux lectures de la classe 7
		if($sale['left'] === 0.0 and $returned['left'] === 0.0) {
			$sale['lines'] = [];
			$replaced = array_filter($replaced, fn(Operation $eOperation) => $eOperation['isCashGap']);
		}

		$this->addReplaced($replaced);

		// Le hors taxes d'un règlement dont la vente ne se trouvera pas, quand son écriture porte sa TVA : à côté du compte
		// du client pour une avance (512 / 4191 et 4457), prise dedans quand elle passe de l'attente au collecté
		$netShare = NULL;

		if($sale['lines'] === [] and $returned['lines'] === [] and $amounts['vatSold'] > 0.0 and $credits !== []) {
			$netShare = ($sale['left'] > 0.0) ? 1.0 : 1 - $amounts['vatSold'] / array_sum(array_column($credits, 'left'));
		}

		$isVatKnown = ($amounts['vatGivenBack'] > 0.0 or ($sale['lines'] === [] and $sale['left'] > 0.0));

		$payment = self::getSalePayment($sale['left'], $debits, $amounts, $hasOther);

		$receivableIds = $this->createSoldReceivables($sale, $debits, $hasNetAdvance, $payment['commissionOwed']);

		$this->readDepositCreditNote($returned, $debits, $credits, $receivableIds);

		foreach(self::draw($credits, $returned['left']) as ['eOperation' => $eOperation, 'amount' => $amount]) {
			$this->addCredit(self::CREDIT_CANCELLATION, $eOperation, $amount, reversal: ['left' => $amount, 'lines' => self::take($returned, $amount)]);
		}

		if($isAlone) {
			$this->transfer($credits, $debits, $receivableIds, $netShare);
		}

		$compensation = self::getCompensation($operations, $amounts['compensation'], $credits);

		$ownerReceipt = $this->getOwnerReceipt($operations, $amounts, $payment);

		// L'exploitant ou l'associé a reçu l'argent de la vente avant que la banque n'en ait sa part
		$received = $amounts['received'] + self::getCommission($amounts, $hasOther) + $ownerReceipt - $payment['commissionOwed'] - $payment['toCheck'] - max($payment['received'] - $amounts['owner'], 0.0);

		// À côté d'une perte sur le client, rien ne dit que l'exploitant ou l'associé a bien reçu le reste : sa part, si elle compte, se signale
		$isUncollected = array_any($operations, fn(Operation $eOperation) => $eOperation['type'] === Operation::DEBIT and \account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], self::UNCOLLECTED_CLASSES));
		$unproven = $isUncollected ? max(round(min($amounts['owner'] - $amounts['ownerPaid'], $ownerReceipt + $compensation), 2), 0.0) : 0.0;

		// Ce que la banque ou la caisse a payé d'une créance est encaissé, même à côté d'un retrait
		$unreceived = round(array_sum(array_column($credits, 'left')) - $received, 2);

		foreach($this->drawOpened($credits, min($compensation, round($amounts['owner'] - $amounts['ownerPaid'], 2), $unreceived)) as ['eOperation' => $eOperation, 'amount' => $amount]) {
			$this->addCredit(self::CREDIT_OTHER, $eOperation, $amount);
			$this->addToCheck($eOperation, $amount);
			$compensation = round($compensation - $amount, 2);
			$unproven = max(round($unproven - $amount, 2), 0.0);
		}

		if(self::hasReceived($operations)) {
			foreach($operations as $eOperation) {
				if($eOperation['type'] === Operation::DEBIT and \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASS)) {
					$this->addCredit(self::CREDIT_SUPPLIER, $eOperation, $eOperation['amount']);
				}
			}
		}

		$credited = array_sum(array_column($credits, 'left'));
		$receipt = $isAlone ? $credited : min($received + $compensation, $credited);

		foreach(self::draw($credits, $receipt - $unproven) as ['eOperation' => $eOperation, 'amount' => $amount]) {
			$this->addCredit(self::CREDIT_RECEIPT, $eOperation, $amount, netShare: $netShare);
		}

		foreach(self::draw($credits, min($receipt, $unproven)) as ['eOperation' => $eOperation, 'amount' => $amount]) {
			$this->addCredit(self::CREDIT_RECEIPT, $eOperation, $amount, netShare: $netShare, isUnproven: TRUE);
		}

		$eOperationFirst = $operations[0];

		// La part de la vente payée dans le groupe même, puis celle d'un avoir aussitôt remboursé
		if($payment['received'] > 0.0) {
			$this->addLines($eOperationFirst, self::take($sale, $payment['received']), self::RATE_EXACT);
		}

		if($returned['left'] > 0.0 and $amounts['paid'] > 0.0) {
			$refunded = min($returned['left'], $amounts['paid']);
			$this->addLines($eOperationFirst, self::take($returned, $refunded), self::RATE_EXACT, sign: -1);
			$amounts['paid'] = round($amounts['paid'] - $refunded, 2);
		}

		if($payment['lost'] > 0.0) {
			self::take($sale, $payment['lost']);
		}

		// À côté d'un autre compte, l'écriture en régularise plusieurs à la fois : la perte ne dit pas quelle vente elle solde
		foreach(self::draw($credits, $hasOther ? 0.0 : $amounts['loss'] - $payment['lost']) as ['eOperation' => $eOperation, 'amount' => $amount]) {
			$this->addCredit(self::CREDIT_LOSS, $eOperation, $amount, extinguishedRank: $isUncollected ? self::EXTINGUISHED_OWED : self::EXTINGUISHED_SETTLED);
		}

		$this->transfer($credits, $debits, $receivableIds, $netShare);

		foreach(self::draw($credits, ($amounts['purchased'] > 0.0) ? $amounts['purchased'] + $amounts['vatPaid'] : 0.0) as ['eOperation' => $eOperation, 'amount' => $amount]) {
			$this->addCredit(self::CREDIT_PURCHASE, $eOperation, $amount, chargeClasses: array_keys($charges[Operation::DEBIT]));
		}

		foreach(self::draw($credits, INF) as ['eOperation' => $eOperation, 'amount' => $amount]) {
			$this->addCredit(self::CREDIT_OTHER, $eOperation, $amount);
			$this->addToCheck($eOperation, $amount);
		}

		if($sale['lines'] !== [] and $sale['left'] > 0.0) {
			$this->addToCheck($eOperationFirst, $sale['left']);
			$this->addUnproven($eOperationFirst, $sale['lines']);
		}

		if($returned['lines'] !== [] and $returned['left'] + $returnedToCheck > 0.0) {
			$this->addToCheck($eOperationFirst, -round($returned['left'] + $returnedToCheck, 2));
		}

		$isCash = array_any($operations, fn(Operation $eOperation) => $eOperation['type'] === Operation::CREDIT and \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::CASH_ACCOUNT_CLASS));

		foreach(self::draw($debits, round($amounts['paid'] - $amounts['ownerGivenBack'], 2)) as ['eOperation' => $eOperation, 'amount' => $amount]) {
			$this->addCredit(self::CREDIT_REFUND, $eOperation, $amount, isCash: $isCash);
		}

		foreach(self::draw($debits, min($amounts['paid'], $amounts['ownerGivenBack'])) as ['eOperation' => $eOperation, 'amount' => $amount]) {
			$this->addCredit(self::CREDIT_REFUND, $eOperation, $amount, isOwner: TRUE);
		}

		$this->readUnsoldDebits($debits, $amounts, $charges[Operation::CREDIT], $isVatKnown, $receivableIds);

	}

	/**
	 * Ce qu'un groupe a de chaque nature. Chaque sens se lit seul : une facture reprend un article en même temps qu'elle en
	 * vend, et le relevé d'un mois écrit en un groupe a des dépenses à côté des règlements.
	 */
	private function sumGroup(array $operations, array $walletShares): array {

		$group = [
			'debits' => [],
			'credits' => [],
			'sale' => ['left' => 0.0, 'lines' => []],
			'returned' => ['left' => 0.0, 'lines' => []],
			'replaced' => [],
			'amounts' => array_fill_keys(['received', 'paid', 'owner', 'ownerPaid', 'ownerGivenBack', 'compensation', 'commission', 'commissionGivenBack', 'retained', 'retainedGivenBack', 'loss', 'discountGivenBack', 'purchased', 'vatSold', 'vatReturned', 'vatPaid', 'vatGivenBack', 'charged', 'granted'], 0.0),
			'charges' => [Operation::DEBIT => [], Operation::CREDIT => []],
			'isAlone' => TRUE,
			'hasOther' => FALSE,
		];

		$isIntermediated = array_any($operations, fn(Operation $eOperation) => $eOperation['type'] === Operation::DEBIT and self::isIntermediary($eOperation['accountLabel']));
		$hasMoney = ($walletShares !== [] or array_any($operations, fn(Operation $eOperation) => \account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], ['5', ...self::OWNER_CLASSES])));

		foreach($operations as $eOperation) {

			$walletShare = $walletShares[$eOperation['id']] ?? 0.0;
			$amount = round($eOperation['amount'] - $walletShare, 2);

			if($walletShare > 0.0) {
				$group['amounts'][($eOperation['type'] === Operation::DEBIT) ? 'received' : 'paid'] += $walletShare;
				$group['isAlone'] = FALSE;

				if($amount === 0.0) {
					continue;
				}

			}

			$nature = self::getNature($eOperation['accountLabel']);
			$debit = ($eOperation['type'] === Operation::DEBIT) ? $amount : 0.0;
			$credit = ($eOperation['type'] === Operation::CREDIT) ? $amount : 0.0;

			if($nature === self::NATURE_CUSTOMER) {
				$group[($debit > 0.0) ? 'debits' : 'credits'][] = ['eOperation' => $eOperation, 'left' => $debit + $credit];
				continue;
			}

			$group['isAlone'] = FALSE;

			if($eOperation['isCashGap']) {
				$group['replaced'][$eOperation['id']] = $eOperation;
			}

			if(self::isInvoicedCharge($eOperation['accountLabel'])) {
				$group['amounts']['charged'] += $credit;
			}

			$chargeClass = self::getChargeClass($eOperation['accountLabel']);

			if($chargeClass !== NULL) {
				$group['charges'][$eOperation['type']][$chargeClass] = ($group['charges'][$eOperation['type']][$chargeClass] ?? 0.0) + $amount;
			}

			switch($nature) {

				case self::NATURE_SALE :
					$key = $this->getAccountKey($eOperation, $isIntermediated);
					$side = ($credit > 0.0) ? 'sale' : 'returned';
					$group[$side]['left'] += $debit + $credit;
					$group[$side]['lines'][$key] = round(($group[$side]['lines'][$key] ?? 0.0) + $debit + $credit, 2);
					$group['replaced'][$eOperation['id']] = $eOperation;
					break;

				case self::NATURE_COLLECTED_VAT :
					$group['sale']['left'] += $credit;
					$group['returned']['left'] += $debit;
					$group['amounts']['vatSold'] += $credit;
					// La reprise d'une avance entrée TVA comprise rend sa taxe au 44587 : son débit au 44571 ne dit pas une avance hors taxes
					$group['amounts']['vatReturned'] += \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::VAT_TO_REGULATE_DEPOSIT_CLASS) ? -$credit : $debit;
					break;

				case self::NATURE_DEDUCTIBLE_VAT :
					$group['amounts']['vatPaid'] += $debit;
					$group['amounts']['vatGivenBack'] += $credit;
					break;

				case self::NATURE_TREASURY :
					$group['amounts']['received'] += $debit;
					$group['amounts']['paid'] += $credit;
					break;

				case self::NATURE_COMPENSATION :
					$group['amounts']['compensation'] += $debit - $credit;
					if(\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], self::OWNER_CLASSES)) {
						$group['amounts']['owner'] += $debit;
						$group['amounts']['ownerPaid'] += $credit;
					}
					break;

				case self::NATURE_COMMISSION :

					if($hasMoney === FALSE and \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], self::DISCOUNT_CLASS)) {
						$group['amounts']['loss'] += $debit;
						$group['amounts']['discountGivenBack'] += $credit;
						break;
					}

					$group['amounts']['commission'] += $debit;
					$group['amounts']['commissionGivenBack'] += $credit;

					if(self::isRetained($eOperation['accountLabel'], $hasMoney)) {
						$group['amounts']['retained'] += $debit;
						$group['amounts']['retainedGivenBack'] += $credit;
					}

					break;

				case self::NATURE_LOSS :
					$group['amounts']['loss'] += $debit - $credit;
					break;

				case self::NATURE_OTHER :
					$group['amounts']['purchased'] += self::isPurchase($eOperation['accountLabel']) ? $debit : 0.0;
					$group['amounts']['granted'] += \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::GRANT_ASSET_CLASS) ? $credit : 0.0;
					$group['hasOther'] = TRUE;
					break;

			}

		}

		// Un bilan repris en une écriture crédite l'exploitant de son capital, et ne rend rien au client
		if(array_any($operations, fn(Operation $eOperation) => in_array($eOperation['accountLabel'][0], ['1', '2', '3'], TRUE) and \account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], self::OWNER_CLASSES) === FALSE)) {
			return $group;
		}

		// L'exploitant ou l'associé rend au client comme la banque, sauf ce qu'il apporte à la banque ou paie à un fournisseur
		$group['amounts']['ownerGivenBack'] = max(round(min($group['amounts']['ownerPaid'], -$group['amounts']['compensation'] - $group['amounts']['received']), 2), 0.0);
		$group['amounts']['paid'] += $group['amounts']['ownerGivenBack'];

		return $group;

	}

	/** Vendue par un intermédiaire, la vente est encaissée le jour où il a reçu l'argent, que l'écriture ne dit pas. */
	private static function isIntermediary(string $accountLabel): bool {

		return (
			\account\AccountLabelLib::isFromClass($accountLabel, \account\AccountSetting::CHARGE_FEES_ACCOUNT_CLASS) and
			\account\AccountLabelLib::isFromClasses($accountLabel, self::PAID_FEES_CLASSES) === FALSE
		);

	}

	/**
	 * L'acheteur retient-il cette charge sur ce qu'il paie ? À côté de la banque ou de la caisse, seul un intermédiaire le fait :
	 * les autres y sont des dépenses payées.
	 */
	private static function isRetained(string $accountLabel, bool $hasMoney): bool {
		return (self::isIntermediary($accountLabel) or ($hasMoney === FALSE and \account\AccountLabelLib::isFromClasses($accountLabel, self::RETAINED_CLASSES)));
	}

	private static function isPurchase(string $accountLabel): bool {

		return (
			\account\AccountLabelLib::isFromClasses($accountLabel, self::PURCHASE_CLASSES) and
			\account\AccountLabelLib::isFromClass($accountLabel, \account\AccountSetting::STOCK_VARIATION_SUPPLIES_CLASS) === FALSE
		);

	}

	private static function isInvoicedCharge(string $accountLabel): bool {

		return (
			\account\AccountLabelLib::isFromClasses($accountLabel, [...self::INVOICED_CHARGE_CLASSES, ...self::RETAINED_CLASSES, ...self::LOSS_CLASSES]) and
			\account\AccountLabelLib::isFromClass($accountLabel, \account\AccountSetting::STOCK_VARIATION_SUPPLIES_CLASS) === FALSE
		);

	}

	/**
	 * Ce qu'un client peut rendre d'une charge : un achat, à deux chiffres parce que son retour s'écrit souvent à un autre de ses
	 * comptes, un rabais, ou ce qu'il a retenu sur une vente.
	 */
	private static function getChargeClass(string $accountLabel): ?string {

		if(\account\AccountLabelLib::isFromClasses($accountLabel, self::PURCHASE_DISCOUNT_CLASSES)) {
			return self::CHARGE_DISCOUNT;
		}

		if(self::isRetained($accountLabel, hasMoney: FALSE)) {
			return self::CHARGE_RETAINED;
		}

		return (self::isPurchase($accountLabel) and self::isInvoicedCharge($accountLabel)) ? substr($accountLabel, 0, 2) : NULL;

	}

	/** La commission que l'écriture retient, avec sa TVA quand rien d'autre n'en a déduit. */
	private static function getCommission(array $amounts, bool $hasOther): float {
		return ($amounts['commission'] > 0.0) ? $amounts['commission'] + ($hasOther ? 0.0 : $amounts['vatPaid']) : 0.0;
	}

	/**
	 * Sépare l'avoir de la vente. L'acheteur y rend sa commission, et ce qu'il reprend, plus petit, porte la vente entière,
	 * comme ce qu'il en devait (`createSoldReceivables()`). Sans avoir, ce crédit corrige la commission de la vente.
	 *
	 * @return float Ce qu'une autre charge laisse à vérifier à côté de la commission, avec sa part des lignes de l'avoir
	 */
	private static function separateReturned(array &$sale, array &$returned, array $debits, array $credits, array &$amounts, bool $hasOther): float {

		if($returned['lines'] === []) {
			foreach(['commission' => 'commissionGivenBack', 'retained' => 'retainedGivenBack', 'loss' => 'discountGivenBack'] as $kept => $givenBack) {
				$amounts[$kept] -= $amounts[$givenBack];
				$amounts[$givenBack] = 0.0;
			}

			// La TVA rendue avec une remise ou un écart est perdue avec eux ; à côté d'une avance, c'est la sienne
			if($sale['lines'] !== [] and $amounts['loss'] > 0.0 and self::getAdvance($debits) === 0.0) {
				$amounts['loss'] += $returned['left'];
				$returned['left'] = 0.0;
			}

		}

		$debited = array_sum(array_column($debits, 'left'));
		$credited = array_sum(array_column($credits, 'left')) + $amounts['paid'];
		$retained = 0.0;

		if($amounts['retainedGivenBack'] > 0.0 and $credited > 0.0) {
			$debited += self::getCommission($amounts, $hasOther);
			$retained = $amounts['retainedGivenBack'] + ($hasOther ? 0.0 : $amounts['vatGivenBack'] * $amounts['retainedGivenBack'] / $amounts['commissionGivenBack']);
		}

		self::mergeReturned($sale, $returned, $debited, $credited + $retained + $amounts['discountGivenBack']);

		$discount = round(min($amounts['discountGivenBack'], $returned['left'] - $credited), 2);

		if($discount > 0.0) {
			self::take($returned, $discount);
		}

		$retained = max(min($retained, $returned['left'] - $credited), 0.0);
		$toCheck = ($retained > 0.0) ? round($returned['left'] - $credited - $retained, 2) : 0.0;

		if($toCheck > 0.0) {
			self::take($returned, $toCheck);
		}

		$returned['left'] = round($returned['left'] - $retained, 2);

		return $toCheck;

	}

	/**
	 * Ce que l'écriture d'une vente en dit de payé. Reçu le jour même : son montant TVA comprise, moins ce que le client doit
	 * encore, moins une perte de la même écriture. Le compte qui a reçu l'argent ne se lit pas, un 108 pouvant n'y être qu'un
	 * retrait de la caisse ; mais sans banque, ni caisse, ni compte de l'exploitant ou d'un associé, rien n'est reçu.
	 *
	 * Une commission retenue n'est pas à retrancher de la recette (BOI-BA-REG-10-20-10 § 100). Elle compte quand le client
	 * paie (`commissionOwed`), au rapport de ce qu'il doit et de ce qui est déjà reçu. Rien ne dit ce que devient le reste
	 * (`toCheck`).
	 *
	 * @return array{received: float, commissionOwed: float, lost: float, toCheck: float}
	 */
	private static function getSalePayment(float $sold, array $debits, array $amounts, bool $hasOther): array {

		$advance = min(self::getAdvance($debits), $sold);
		$owed = min(array_sum(array_column($debits, 'left')) - $advance, $sold - $advance);

		$left = max(round($sold - $advance - $owed, 2), 0.0);
		$lost = min($left, $amounts['loss']);
		$left = round($left - $lost, 2);

		$isReceived = ($amounts['received'] > 0.0 or $amounts['owner'] > 0.0);

		$commission = self::getCommission($amounts, $hasOther);

		if($commission > 0.0) {
			$commission *= min(max($amounts['retained'], 0.0) / $amounts['commission'], 1.0);
		}

		$commission = min($commission, $left);
		$received = $isReceived ? $left - $commission : 0.0;

		$commissionOwed = ($owed > 0.0) ? round($commission * $owed / ($owed + $received), 2) : 0.0;

		return [
			'received' => $isReceived ? round($left - $commissionOwed, 2) : 0.0,
			'commissionOwed' => $commissionOwed,
			'lost' => $lost,
			'toCheck' => $isReceived ? 0.0 : round($left - $commissionOwed, 2),
		];

	}

	/**
	 * Ce que l'écriture reprend (un article en retour, une remise) se retranche de sa vente quand le client ne doit que la
	 * différence. Ce que les clients doivent en plus est l'avoir d'un autre, porté à son compte ou rendu par la banque : le
	 * journal d'un mois en un groupe a les deux.
	 */
	private static function mergeReturned(array &$sale, array &$returned, float $debited, float $credited): void {

		$net = $sale['left'] - $returned['left'];
		$apart = round(max(-$net, ($returned['lines'] === []) ? 0.0 : min($returned['left'], $debited - $net, $credited), 0.0), 2);
		$merged = round($returned['left'] - $apart, 2);

		if($merged > 0.0) {

			foreach(self::take($returned, $merged) as $key => $amount) {
				$sale['lines'][$key] = round(($sale['lines'][$key] ?? 0.0) - $amount, 2);
			}

		}

		$sale['left'] = round($net + $apart, 2);
		$returned['left'] = $apart;

	}

	private static function getAdvance(array $debits): float {
		return array_sum(array_map(fn(array $debit) => self::isAdvance($debit['eOperation']['accountLabel']) ? $debit['left'] : 0.0, $debits));
	}

	/**
	 * L'avance que la facture reprend est-elle entrée hors taxes ? Sa TVA vient alors au débit de la facture. Un article en
	 * retour y rend aussi la sienne : au taux moyen de la vente, ce qui reste après lui est plus près de la TVA de l'avance,
	 * ou de zéro.
	 */
	private static function hasNetAdvance(array $debits, array $sale, array $returned, array $amounts): bool {

		$sold = array_sum($sale['lines']);

		if($returned['lines'] === [] or $sold <= 0.0) {
			return (round($amounts['vatReturned'], 2) > 0.0);
		}

		$rate = $amounts['vatSold'] / $sold;

		return ($amounts['vatReturned'] - array_sum($returned['lines']) * $rate > self::getAdvance($debits) * $rate / 2);

	}

	/**
	 * L'avoir d'un acompte facturé : le compte de l'avance le porte hors taxes, et sa TVA vient à côté. Le client en est
	 * crédité comme de tout avoir, et le débit de l'avance attend ce que l'acompte y avait laissé.
	 */
	private function readDepositCreditNote(array &$returned, array &$debits, array $credits, array &$receivableIds): void {

		if($returned['lines'] !== [] or $returned['left'] <= 0.0) {
			return;
		}

		$left = array_sum(array_map(fn(array $credit) => self::isAdvance($credit['eOperation']['accountLabel']) ? 0.0 : $credit['left'], $credits)) - $returned['left'];

		foreach($debits as $position => $debit) {

			$amount = round(min($debit['left'], $left), 2);

			if($amount <= 0.0 or self::isAdvance($debit['eOperation']['accountLabel']) === FALSE) {
				continue;
			}

			$left -= $amount;
			$debits[$position]['left'] = round($debit['left'] - $amount, 2);

			$returned['left'] = round($returned['left'] + $amount, 2);
			$returned['lines'][self::UNKNOWN_SALE] = round(($returned['lines'][self::UNKNOWN_SALE] ?? 0.0) + $amount, 2);

			$this->addToReceivable($receivableIds, $position, $debit['eOperation'], $amount, [self::UNKNOWN_SALE => $amount]);

		}

	}

	/**
	 * Un débit que la vente n'explique pas est une dépense refacturée ou une perte reprise, hors taxes quand l'écriture en
	 * rend la TVA. « Les subventions et primes d'équipement, bien que perçues dans le cadre de l'exploitation, sont exclues »
	 * (BOI-BA-BASE-15-10 § 250). Pour le reste, rien ne dit si ce que le client paiera est une recette.
	 */
	private function readUnsoldDebits(array $debits, array $amounts, array $charges, bool $isVatKnown, array $receivableIds): void {

		// Sans vente ni charge au crédit, la TVA rendue est celle d'une immobilisation retournée
		$charge = ['left' => ($amounts['charged'] > 0.0 or $receivableIds !== []) ? round($amounts['charged'] + $amounts['vatGivenBack'], 2) : 0.0, 'lines' => [$isVatKnown ? self::UNKNOWN_SALE : self::UNKNOWN_VAT => round($amounts['charged'], 2)]];
		$granted = $amounts['granted'];

		foreach(self::draw($debits, INF) as ['eOperation' => $eOperation, 'amount' => $amount, 'position' => $position]) {

			// Une avance compte à sa réception, quel que soit le compte qui la reprend
			if(self::isAdvance($eOperation['accountLabel'])) {
				$this->addToReceivable($receivableIds, $position, $eOperation, $amount, [self::UNKNOWN_VAT => $amount]);
				continue;
			}

			$charged = min($amount, $charge['left']);
			$lines = ($charged > 0.0) ? self::take($charge, $charged) : [];

			$excluded = min(round($amount - $charged, 2), $granted);
			$granted -= $excluded;

			$toCheck = round($amount - $charged - $excluded, 2);

			$this->addToReceivable($receivableIds, $position, $eOperation, $amount, ($toCheck > 0.0) ? $lines + [self::TO_CHECK => $toCheck] : $lines);

			if($charged > 0.0 and $amounts['charged'] > 0.0) {
				$this->chargedReceivables[] = [
					'id' => $receivableIds[$position],
					'left' => $charged,
					'lines' => $lines,
					'shares' => array_map(fn(float $charge) => $charge / $amounts['charged'], $charges),
				];
			}

		}

	}

	/**
	 * Une charge au crédit face à un client est une dépense qu'on lui refacture, sauf ce qu'il rend. Il rend un achat dans la
	 * limite de ce qu'il a déjà vendu dans la même classe, que la banque l'ait payé ou non, et un rabais quel que soit l'achat :
	 * ce débit réduit l'achat, et ce que le client en paie est à vérifier.
	 *
	 * La commission, la cotisation ou la taxe qu'il rend a déjà compté avec sa vente, prise en entier : rien n'en compte, et ce
	 * qui dépasse ce qu'il a retenu est à vérifier.
	 */
	private function readGivenBack(): void {

		$purchases = array_filter($this->credits, fn(array $credit) => $credit['type'] === self::CREDIT_PURCHASE);

		foreach($this->chargedReceivables as ['id' => $id, 'left' => $left, 'lines' => $lines, 'shares' => $shares]) {

			$eOperation = $this->receivables[$id]['eOperation'];
			$charge = ['left' => $left, 'lines' => $lines];

			foreach($shares as $class => $share) {

				$amount = min(round($left * $share, 2), $charge['left']);

				if($amount <= 0.0) {
					continue;
				}

				if($class === self::CHARGE_RETAINED) {
					$givenBack = $amount;
					$toCheck = round($amount - $this->giveBackRetention($eOperation, $amount), 2);
				} else {
					$givenBack = ($class === self::CHARGE_DISCOUNT) ? $amount : self::returnPurchase($eOperation, (string)$class, $amount, $purchases);
					$toCheck = $givenBack;
				}

				if($givenBack <= 0.0) {
					continue;
				}

				$this->move($id, -$givenBack, array_map(fn(float $line) => -$line, self::take($charge, $givenBack)), $eOperation['date']);

				if($toCheck > 0.0) {
					$this->createReceivable($eOperation, $toCheck, [self::TO_CHECK => $toCheck]);
				}

				if($givenBack > $toCheck) {
					$this->createReceivable($eOperation, round($givenBack - $toCheck, 2));
				}

			}

		}

	}

	/** Ce qui, de ce montant, est le retour d'un achat déjà fait au même client. Sur un compte collectif, rien ne dit que ce soit lui. */
	private static function returnPurchase(Operation $eOperation, string $class, float $amount, array &$purchases): float {

		$customer = self::getCustomer($eOperation);
		$left = $amount;

		foreach($purchases as $position => $credit) {

			if(
				$credit['date'] > $eOperation['date'] or
				self::isSameCustomer($customer, $credit['customer']) === FALSE or
				in_array($class, array_map(strval(...), $credit['chargeClasses']), TRUE) === FALSE
			) {
				continue;
			}

			$returned = min($left, $purchases[$position]['left']);
			$purchases[$position]['left'] = round($purchases[$position]['left'] - $returned, 2);
			$left = round($left - $returned, 2);

		}

		return round($amount - $left, 2);

	}

	/** Ce qui, de ce montant, avait été retenu par le même client. */
	private function giveBackRetention(Operation $eOperation, float $amount): float {

		$retentions = array_filter($this->retentions, fn(array $retention) => $retention['date'] <= $eOperation['date']);
		$retained = array_sum(array_map(fn(int $index) => $this->retentions[$index]['amount'], self::getRefundable($eOperation, $retentions)));

		$givenBack = max(min($amount, round($retained, 2)), 0.0);
		$this->addRetention($eOperation, -$givenBack);

		return $givenBack;

	}

	private function addRetention(Operation $eOperation, float $amount): void {
		$this->retentions[] = ['date' => $eOperation['date'], 'customer' => self::getCustomer($eOperation), 'amount' => $amount];
	}

	/**
	 * Le port facturé au client, hors taxes, que l'écriture de sa vente crédite au 624 ou au 626 ; négatif quand elle le lui
	 * rend. « L'assiette du bénéfice en micro-BA inclut l'ensemble des sommes encaissées dans le cadre de l'exploitation »
	 * (BOI-BA-BASE-15-10 § 90), et le § 80 ne l'exclut pas.
	 *
	 * Avec un fournisseur dans l'écriture, le crédit annule une dépense. Sans vente, il est aussi bien le remboursement d'un
	 * transporteur : il reste hors des recettes.
	 *
	 * Pour les limites du régime, le port d'une vente au départ ne compte pas (BOI-BA-REG-10-20-10 § 220). Les écritures ne
	 * disent pas quelle vente c'est : compté, il prévient trop tôt, jamais trop tard.
	 */
	private static function getShipping(array $operations): float {

		$sale = 0.0;
		$shipping = [Operation::DEBIT => 0.0, Operation::CREDIT => 0.0];

		foreach($operations as $eOperation) {

			if(\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_CLASS)) {
				return 0.0;
			}

			if(\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], IncomeBookLib::SALES_CLASS)) {
				$sale -= $eOperation->getSignedAmount();
			} else if(\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], self::SHIPPING_CLASSES)) {
				$shipping[$eOperation['type']] += $eOperation['amount'];
			}

		}

		$sale = round($sale, 2);

		if($sale > 0.0) {
			return round($shipping[Operation::CREDIT], 2);
		}

		if($sale < 0.0 and self::isShippingPaid($operations) === FALSE) {
			return -round($shipping[Operation::DEBIT], 2);
		}

		return 0.0;

	}

	/**
	 * À côté d'un avoir, le débit du port est-il un transport payé par la banque ? Oui dans le relevé d'un mois, où elle a
	 * aussi reçu, et quand le compte du client porte déjà tout l'avoir de la vente. Sinon la banque rend au client le port
	 * avec le reste.
	 */
	private static function isShippingPaid(array $operations): bool {

		$returned = 0.0;
		$credited = 0.0;
		$hasPaid = FALSE;

		foreach($operations as $eOperation) {

			$signed = $eOperation->getSignedAmount();

			switch(self::getNature($eOperation['accountLabel'])) {

				case self::NATURE_CUSTOMER :
					$credited -= $signed;
					break;

				case self::NATURE_SALE :
				case self::NATURE_COLLECTED_VAT :
					$returned += $signed;
					break;

				case self::NATURE_TREASURY :
					if($signed > 0.0) {
						return TRUE;
					}
					$hasPaid = TRUE;
					break;

				case self::NATURE_COMPENSATION :
					$hasPaid = ($hasPaid or ($signed < 0.0 and \account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], self::OWNER_CLASSES)));
					break;

			}

		}

		return ($hasPaid and round($returned - $credited, 2) === 0.0);

	}

	/** Le port est « un élément du prix de vente » (BOI-BA-REG-10-20-10 § 210) : il suit les comptes de sa vente, et sa TVA la sienne. */
	private function addShipping(array &$sale, float $shipping, float $vat): void {

		$sale['left'] += $shipping + $vat;

		foreach($this->shareShipping($sale['lines'], $shipping) as $key => $amount) {
			$sale['lines'][$key] = round($sale['lines'][$key] + $amount, 2);
		}

	}

	/** Chaque compte de vente prend sa part du port, le dernier le reste. */
	private function shareShipping(array $lines, float $shipping): array {

		$sales = array_filter($lines, fn(string $key) => str_starts_with($this->accounts[$key]['accountLabel'], IncomeBookLib::SALES_CLASS), ARRAY_FILTER_USE_KEY);
		$total = array_sum($sales);

		$shares = [];
		$left = $shipping;

		foreach($sales as $key => $amount) {
			$shares[$key] = ($key === array_key_last($sales)) ? round($left, 2) : round($shipping * $amount / $total, 2);
			$left -= $shares[$key];
		}

		return $shares;

	}

	/** Le port d'une vente payée au comptant, ou rendu avec elle : la classe 7 compte déjà la vente, à la même date. */
	private function readShippingPaidOnTheSpot(array $operations): void {

		if(
			in_array(substr((string)$operations[0]['hash'], -1), self::HASH_LETTERS_EXCLUDED, TRUE) or
			array_any($operations, fn(Operation $eOperation) => \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::THIRD_ACCOUNT_CUSTOMER_CLASS))
		) {
			return;
		}

		$shipping = self::getShipping($operations);
		$type = ($shipping > 0.0) ? Operation::DEBIT : Operation::CREDIT;

		if(
			$shipping === 0.0 or
			array_any($operations, fn(Operation $eOperation) => $eOperation['type'] === $type and self::getNature($eOperation['accountLabel']) === self::NATURE_TREASURY) === FALSE
		) {
			return;
		}

		$lines = [];

		foreach($operations as $eOperation) {
			if(self::getNature($eOperation['accountLabel']) === self::NATURE_SALE) {
				$key = $this->getAccountKey($eOperation);
				$lines[$key] = ($lines[$key] ?? 0.0) - $eOperation->getSignedAmount();
			}
		}

		$this->addLines($operations[0], $this->shareShipping($lines, $shipping), self::RATE_EXACT);

	}

	/**
	 * Prend aux crédits du premier jour de l'exercice ce qui solde, contre un compte courant ou celui de l'exploitant, une créance que
	 * l'ouverture vient de reporter. Une telle écriture répartit souvent un déficit ou annule un doublon : elle ne dit pas qu'un client a
	 * payé, alors que le même solde en cours d'année le dit.
	 */
	private function drawOpened(array &$credits, float $available): array {

		$drawn = [];

		foreach($credits as $position => ['eOperation' => $eOperation]) {

			$financialYearId = $eOperation['financialYear']['id'];

			if($eOperation['date'] !== $this->cFinancialYear[$financialYearId]['startDate']) {
				continue;
			}

			$credit = [$position => $credits[$position]];
			$lines = self::draw($credit, min($available, $this->openedAmounts[$financialYearId][$eOperation['accountLabel']] ?? 0.0));

			foreach($lines as $line) {
				$credits[$position] = $credit[$position];
				$this->openedAmounts[$financialYearId][$eOperation['accountLabel']] = round($this->openedAmounts[$financialYearId][$eOperation['accountLabel']] - $line['amount'], 2);
				$available = round($available - $line['amount'], 2);
				$drawn[] = $line;
			}

		}

		return $drawn;

	}

	/** Prend un montant sur des lignes, de la première à la dernière. */
	private static function draw(array &$lines, float $available): array {

		$drawn = [];

		foreach($lines as $position => $line) {

			$amount = round(min($line['left'], $available), 2);

			if($amount <= 0.0) {
				continue;
			}

			$lines[$position]['left'] = round($line['left'] - $amount, 2);
			$available -= $amount;

			$drawn[] = ['eOperation' => $line['eOperation'], 'amount' => $amount, 'position' => $position];

		}

		return $drawn;

	}

	/**
	 * Ce que porte de hors taxes, compte par compte, la part d'un montant TTC. Le dernier qui se sert prend le reste, pour
	 * que le total soit celui de la vente au centime.
	 */
	private static function take(array &$composition, float $amount, ?float $share = NULL): array {

		$left = round($composition['left'] - $amount, 2);
		$share ??= $amount / $composition['left'];

		$taken = [];

		foreach($composition['lines'] as $key => $line) {
			$taken[$key] = ($left === 0.0) ? $line : round($line * $share, 2);
			$composition['lines'][$key] = round($line - $taken[$key], 2);
		}

		$composition['left'] = $left;

		return $taken;

	}

	/**
	 * Ce que des lignes que `take()` vient de prendre doivent à une créance reprise, ligne par ligne, dans la proportion prise et
	 * au centime : une ligne qui ne vient que de cette créance le reste après chaque règlement.
	 */
	private static function takeCarried(array &$composition, array $taken): array {

		$carried = [];

		foreach($composition['carried'] as $key => $amount) {

			$line = round($composition['lines'][$key] + $taken[$key], 2);

			$carried[$key] = ($line !== 0.0) ? round($taken[$key] * ($amount / $line), 2) : 0.0;
			$composition['carried'][$key] = round($amount - $carried[$key], 2);

		}

		return $carried;

	}

	/**
	 * La pièce d'une facture porte son client pour le total, puis le crédite de l'avance qu'elle reprend
	 * (`\preaccounting\FecLib::generateAdvanceTakeover()`) : seul le solde lui reste dû.
	 */
	private static function offsetAdvances(array &$credits, array &$debits): void {

		$advance = self::getAdvance($debits);

		foreach($credits as $positionCredit => $credit) {

			foreach($debits as $positionDebit => $debit) {

				if(
					self::isAdvance($credit['eOperation']['accountLabel']) or
					array_intersect(self::getCustomerKeys($credit['eOperation']), self::getCustomerKeys($debit['eOperation'])) === []
				) {
					continue;
				}

				$amount = round(min($advance, $credits[$positionCredit]['left'], $debits[$positionDebit]['left']), 2);

				$credits[$positionCredit]['left'] = round($credits[$positionCredit]['left'] - $amount, 2);
				$debits[$positionDebit]['left'] = round($debits[$positionDebit]['left'] - $amount, 2);
				$advance -= $amount;

			}

		}

	}

	/**
	 * Les créances nées de la vente du groupe, chacune sa part. La reprise d'une avance entrée hors taxes vaut son montant,
	 * et le solde du client prend le reste : la TVA de l'avance vient alors au débit dans la pièce de la facture. Avec la
	 * commission retenue, le client paie sa part de la vente entière d'un montant plus petit.
	 */
	private function createSoldReceivables(array &$sale, array &$debits, bool $hasNetAdvance, float $commission): array {

		$receivableIds = [];

		if($sale['left'] <= 0.0) {
			return $receivableIds;
		}

		uasort($debits, fn(array $debit1, array $debit2) => (int)self::isAdvance($debit2['eOperation']['accountLabel']) <=> (int)self::isAdvance($debit1['eOperation']['accountLabel']));

		$ht = array_sum($sale['lines']);
		$owed = min(array_sum(array_column($debits, 'left')), $sale['left']) - min(self::getAdvance($debits), $sale['left']);

		foreach(self::draw($debits, $sale['left']) as ['eOperation' => $eOperation, 'amount' => $amount, 'position' => $position]) {

			if(self::isAdvance($eOperation['accountLabel'])) {
				$lines = self::take($sale, $amount, ($hasNetAdvance and $ht > $amount) ? $amount / array_sum($sale['lines']) : NULL);
			} else {

				$retained = round($commission * $amount / $owed, 2);
				$lines = self::take($sale, round($amount + $retained, 2));

				$commission -= $retained;
				$owed -= $amount;

			}

			$this->addToReceivable($receivableIds, $position, $eOperation, $amount, $lines);

		}

		return $receivableIds;

	}

	/**
	 * Une créance passe d'un compte de client à un autre avec ce qu'elle porte, vers la clientèle douteuse par exemple. Un
	 * acompte facturé en fait naître une au compte du client : sa reprise, dans une facture à venir, ne comptera rien.
	 */
	private function transfer(array &$credits, array &$debits, array &$receivableIds, ?float $netShare): void {

		foreach($credits as $position => $credit) {

			foreach(self::draw($debits, $credit['left']) as ['eOperation' => $eOperation, 'amount' => $amount, 'position' => $positionDebit]) {

				$credits[$position]['left'] = round($credits[$position]['left'] - $amount, 2);

				$receivableIds[$positionDebit] ??= $this->createReceivable($eOperation);

				if(self::isAdvance($credit['eOperation']['accountLabel']) and self::isAdvance($eOperation['accountLabel']) === FALSE) {
					$this->move($receivableIds[$positionDebit], $amount, [($netShare === NULL) ? self::UNKNOWN_VAT : self::UNKNOWN_SALE => $amount], $eOperation['date']);
					$this->addCredit(self::CREDIT_LOSS, $credit['eOperation'], $amount, receivableId: $receivableIds[$positionDebit], netShare: $netShare, isPending: TRUE);
					continue;
				}

				$this->addCredit(self::CREDIT_TRANSFER, $credit['eOperation'], $amount, receivableId: $receivableIds[$positionDebit], netShare: $netShare);

			}

		}

	}

	/**
	 * Les constatations de la clôture, une pièce par compte de tiers (`\financialYear\EntryBalanceLib::getHtRatiosByPiece()`
	 * les découpe de même). Celle que l'ouverture suivante contre-passe ne laisse aucune créance. Les autres se règlent
	 * comme des factures, sans que leur vente ait jamais compté. La créance que la clôture passe en perte s'éteint : son écriture n'a que des
	 * ventes que leur client ne paiera pas.
	 */
	private function readAccruals(array $operations, array $reversals): void {

		$isLost = array_any($operations, fn(Operation $eOperation) => $eOperation['type'] === Operation::DEBIT and \account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], self::UNCOLLECTED_CLASSES));

		$pieces = [];
		$position = -1;

		foreach($operations as $eOperation) {

			if(self::isCustomer($eOperation['accountLabel']) or \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_CLASS)) {
				$position++;
			}

			$pieces[$position][] = $eOperation;

		}

		foreach($pieces as $piece) {

			$eOperationFirst = $piece[0];

			if(
				self::isCustomer($eOperationFirst['accountLabel']) === FALSE or
				self::isAdvance($eOperationFirst['accountLabel']) or
				in_array($this->getReversedKey($eOperationFirst), $reversals, TRUE)
			) {
				continue;
			}

			if($eOperationFirst['type'] === Operation::CREDIT) {

				if($isLost) {
					$this->addCredit(self::CREDIT_LOSS, $eOperationFirst, $eOperationFirst['amount'], extinguishedRank: self::EXTINGUISHED_OWED);
				}

				continue;

			}

			$lines = [];

			foreach($piece as $eOperation) {
				if(self::getNature($eOperation['accountLabel']) === self::NATURE_SALE) {
					$key = $this->getAccountKey($eOperation);
					$lines[$key] = round(($lines[$key] ?? 0.0) - $eOperation->getSignedAmount(), 2);
				}
			}

			$this->createReceivable($eOperationFirst, $eOperationFirst['amount'], $lines);

		}

	}

	/** Les lignes de clients que l'ouverture contre-passe des constatations de la clôture. */
	private function getAccrualReversals(array $groups): array {

		$reversals = [];

		foreach($groups as $hash => $operations) {

			if(str_ends_with($hash, JournalSetting::HASH_LETTER_ACCRUAL.JournalSetting::HASH_LETTER_RETAINED) === FALSE) {
				continue;
			}

			foreach($operations as $eOperation) {
				if(self::isCustomer($eOperation['accountLabel'])) {
					$reversals[] = self::getReversalKey($eOperation, $eOperation['type'], $eOperation['financialYear']);
				}
			}

		}

		return $reversals;

	}

	/**
	 * Les groupes qui corrigent à la main une constatation trop élevée, quand l'ouverture suivante contre-passe l'une et l'autre : les
	 * livres n'en gardent rien, et le client ne doit ni l'une ni l'autre. Il faut les deux lignes inverses, le même exercice, le même
	 * compte et le même client, ou aucun des deux côtés, et une constatation dont les corrections n'ont pas déjà pris le montant.
	 *
	 * Un vrai avoir écrit au journal extournable se tait aussi : 30,00 rendus à un client dont la clôture constate 66,20 au même compte.
	 * L'ouverture l'annule dans les livres, où le client doit toujours ces 30,00, et son remboursement baisse les recettes par sa ligne
	 * de banque.
	 *
	 * @param array $reversals Les constatations contre-passées, par `getReversalKey()`
	 * @return array Les empreintes de ces groupes
	 */
	private function getAccrualCorrections(array $groups, array $reversals): array {

		$accruals = [];
		$creditsReversed = [];

		foreach($groups as $hash => $operations) {

			$letter = substr((string)$hash, -1);

			foreach($operations as $eOperation) {

				if(self::isCustomer($eOperation['accountLabel']) === FALSE or $eOperation['type'] !== Operation::DEBIT) {
					continue;
				}

				if($letter === JournalSetting::HASH_LETTER_RETAINED) {
					$creditsReversed[] = self::getReversalKey($eOperation, Operation::DEBIT, $eOperation['financialYear']);
				} else if($letter === JournalSetting::HASH_LETTER_ACCRUAL and in_array($this->getReversedKey($eOperation), $reversals, TRUE)) {
					$accruals[] = ['eOperation' => $eOperation, 'left' => $eOperation['amount']];
				}

			}

		}

		if($accruals === [] or $creditsReversed === []) {
			return [];
		}

		$corrections = [];

		foreach($groups as $hash => $operations) {

			$eOperation = self::getCorrection($operations);

			if($eOperation->empty()) {
				continue;
			}

			$positionReversed = array_search($this->getReversedKey($eOperation), $creditsReversed, TRUE);
			$positionAccrual = array_find_key($accruals, fn(array $accrual) => (
				$accrual['left'] >= $eOperation['amount'] and
				$accrual['eOperation']['financialYear']['id'] === $eOperation['financialYear']['id'] and
				$accrual['eOperation']['accountLabel'] === $eOperation['accountLabel'] and
				self::getThirdPartyId($accrual['eOperation']) === self::getThirdPartyId($eOperation)
			));

			if($positionReversed === FALSE or $positionAccrual === NULL) {
				continue;
			}

			unset($creditsReversed[$positionReversed]);
			$accruals[$positionAccrual]['left'] = round($accruals[$positionAccrual]['left'] - $eOperation['amount'], 2);

			$corrections[] = $hash;

		}

		return $corrections;

	}

	/** La ligne du client dans un avoir ou une perte, seule en face du produit, de sa TVA ou de la charge : la banque n'y est pas. */
	private static function getCorrection(array $operations): Operation {

		$customers = array_filter($operations, fn(Operation $eOperation) => self::isCustomer($eOperation['accountLabel']));
		$eOperation = reset($customers);

		if(
			count($customers) !== 1 or
			$eOperation['type'] !== Operation::CREDIT or
			self::isAdvance($eOperation['accountLabel']) or
			in_array(substr((string)$eOperation['hash'], -1), self::HASH_LETTERS_EXCLUDED, TRUE) or
			array_any($operations, fn(Operation $eOperationOther) => in_array(self::getNature($eOperationOther['accountLabel']), [self::NATURE_CUSTOMER, self::NATURE_SALE, self::NATURE_COLLECTED_VAT, self::NATURE_LOSS], TRUE) === FALSE)
		) {
			return new Operation();
		}

		return $eOperation;

	}

	private static function getThirdPartyId(Operation $eOperation): int {
		return $eOperation['thirdParty']->empty() ? 0 : $eOperation['thirdParty']['id'];
	}

	/** La clé de la ligne qui contre-passerait celle-ci, dans l'exercice qui suit le sien. Sans exercice suivant, aucune ne l'a contre-passée. */
	private function getReversedKey(Operation $eOperation): ?string {

		$endDate = $this->cFinancialYear[$eOperation['financialYear']['id']]['endDate'];
		$eFinancialYearNext = $this->cFinancialYear->find(fn(\financialYear\FinancialYear $eFinancialYear) => $eFinancialYear['startDate'] > $endDate, limit: 1, default: new \financialYear\FinancialYear());

		if($eFinancialYearNext->empty()) {
			return NULL;
		}

		return self::getReversalKey($eOperation, ($eOperation['type'] === Operation::DEBIT) ? Operation::CREDIT : Operation::DEBIT, $eFinancialYearNext);

	}

	private static function getReversalKey(Operation $eOperation, string $type, \financialYear\FinancialYear $eFinancialYear): string {
		return implode('-', [$eFinancialYear['id'], $eOperation['accountLabel'], self::getThirdPartyId($eOperation), $type, number_format($eOperation['amount'], 2, '.', '')]);
	}

	/**
	 * L'ouverture contre-passe une facture à établir saisie à la main : la créance tombe sans être reçue. Le groupe mêle les
	 * clients et les fournisseurs, et ne se lit que par ses lignes de clients.
	 */
	private function readReversals(array $operations): void {

		if(OperationLib::isAccrualHash(substr((string)$operations[0]['hash'], 0, -1))) {
			return;
		}

		foreach($operations as $eOperation) {
			if(self::isCustomer($eOperation['accountLabel']) and $eOperation['type'] === Operation::CREDIT) {
				$this->addCredit(self::CREDIT_LOSS, $eOperation, $eOperation['amount'], isReversal: TRUE);
			}
		}

	}

	/**
	 * Les à-nouveaux d'un premier exercice, ou qui suit un livre des recettes, sont des créances dont la vente n'est pas dans
	 * les écritures : leur hors taxes se lit à la TVA en attente que la même ouverture reporte, s'il y en a. Ceux d'un
	 * exercice qui en suit un autre redisent des créances déjà lues.
	 */
	private function readOpenings(array $operations): void {

		$receivables = [];
		$vat = 0.0;

		foreach($operations as $eOperation) {

			if(self::isCustomer($eOperation['accountLabel']) === FALSE) {
				if(self::getNature($eOperation['accountLabel']) === self::NATURE_COLLECTED_VAT) {
					$vat -= $eOperation->getSignedAmount();
				}
			} else if($eOperation['type'] === Operation::DEBIT) {
				$receivables[] = $eOperation;
			} else {
				// Reçue avant le premier exercice, l'avance a compté l'année où elle est entrée
				$this->addCredit(self::CREDIT_LOSS, $eOperation, $eOperation['amount'], isPending: TRUE);
			}

		}

		if($receivables === []) {
			return;
		}

		$this->openedYears[(int)substr($receivables[0]['date'], 0, 4)] = TRUE;

		$share = 1 - max($vat, 0.0) / array_sum(array_map(fn(Operation $eOperation) => $eOperation['amount'], $receivables));

		foreach($receivables as $eOperation) {

			$lines = ($share < 1.0) ? [self::UNKNOWN_SALE => round($eOperation['amount'] * $share, 2)] : [self::UNKNOWN_VAT => $eOperation['amount']];

			$this->createReceivable($eOperation, $eOperation['amount'], $lines, ($share < 1.0) ? self::RATE_ESTIMATED : self::RATE_EXACT, carried: $lines);

		}

	}

	/** L'exercice en suit-il un autre tenu en comptabilité, dont ses à-nouveaux reportent les créances ? */
	private function isFollowing(\financialYear\FinancialYear $eFinancialYear): bool {

		$dayBefore = date('Y-m-d', strtotime($this->cFinancialYear[$eFinancialYear['id']]['startDate'].' - 1 day'));

		return $this->cFinancialYear->contains(fn(\financialYear\FinancialYear $eFinancialYearBefore) => (
			$eFinancialYearBefore->isCashReceipts() === FALSE and
			$eFinancialYearBefore['endDate'] === $dayBefore
		));

	}

	private function createReceivable(Operation $eOperation, float $amount = 0.0, array $lines = [], string $rate = self::RATE_EXACT, ?array $keys = NULL, array $carried = []): int {

		$id = count($this->receivables);

		$this->receivables[$id] = [
			'accountLabel' => $eOperation['accountLabel'],
			'thirdPartyId' => $eOperation['eThirdPartyCustomer']->empty() ? NULL : $eOperation['eThirdPartyCustomer']['id'],
			'eOperation' => $eOperation,
			'date' => $eOperation['date'],
			// Les années des ventes de chaque ligne d'une masse de créances, qui a la date de la plus ancienne (`gather()`)
			'years' => [],
			// Une masse de créances mêle les clients
			'customer' => ($keys === NULL) ? self::getCustomer($eOperation) : NULL,
			'isAdvance' => self::isAdvance($eOperation['accountLabel']),
			// Son montant entier, que ses règlements ne changent pas
			'amount' => $amount,
			'left' => 0.0,
			'lines' => [],
			'rate' => $rate,
			// Ce que chaque ligne doit à une créance reprise à une ouverture, dont la vente n'est pas dans les écritures
			'carried' => [],
			'keys' => $keys ?? self::getCustomerKeys($eOperation),
			// Ce que des masses de créances en ont pris, chacune son `id` et son hors taxes (`gather()`)
			'gathered' => [],
			// Un avoir l'a-t-il déjà pour vente ?
			'isCancelled' => FALSE,
			// Un règlement qui n'est pas de son montant, ni de sa pièce, en a-t-il payé une part ?
			'isShared' => FALSE,
			// Son règlement, que rien ne nomme, pouvait-il en payer une autre ?
			'isDoubtful' => FALSE,
		];

		$this->move($id, $amount, $lines, $eOperation['date'], $carried);

		if($keys !== NULL) {
			return $id;
		}

		if(self::isCollectiveAccount($eOperation['accountLabel'])) {

			$key = self::getMixedKey($eOperation);
			$this->collective[$key] ??= [];

			if($eOperation['eThirdPartyCustomer']->notEmpty()) {
				$this->collective[$key][$eOperation['eThirdPartyCustomer']['id']][] = $id;
			}

		}

		$documents = self::getDocumentKeys($eOperation);

		foreach($documents as $document) {
			$this->receivablesByDocument[$document][] = $id;
		}

		if($documents !== []) {
			$this->receivablesByOpening[LetteringLib::getOpeningKey($eOperation)][] = $id;
			$this->receivablesByUnnamedOpening[self::getUnnamedOpeningKey($eOperation)][] = $id;
		}

		return $id;

	}

	private function addToReceivable(array &$receivableIds, int $position, Operation $eOperation, float $amount, array $lines): void {

		$receivableIds[$position] ??= $this->createReceivable($eOperation);

		$this->move($receivableIds[$position], $amount, $lines, $eOperation['date']);

	}

	/** Une créance, ou une masse de créances, dont ni la vente ni la TVA ne sont dans les écritures : comptée pour tout son montant. */
	private static function isUnknown(array $composition): bool {
		return ($composition['left'] > 0.0 and ($composition['lines'][self::UNKNOWN_VAT] ?? 0.0) === $composition['left']);
	}

	/**
	 * Ajoute à une créance, ou en retire, et garde la date : le reste dû se lit à la fin de chaque année.
	 *
	 * @param ?array $carried Ce que ces lignes doivent à une créance reprise, ou NULL quand elles ne sont pas une part de la créance
	 */
	private function move(int $id, float $amount, array $lines, string $date, ?array $carried = NULL): void {

		if($amount > 0.0) {
			$this->open($id);
		}

		$carried ??= self::getCarriedMove($this->receivables[$id], $lines);

		foreach($carried as $key => $line) {
			$this->receivables[$id]['carried'][$key] = round(($this->receivables[$id]['carried'][$key] ?? 0.0) + $line, 2);
		}

		$this->receivables[$id]['left'] = round($this->receivables[$id]['left'] + $amount, 2);

		foreach($lines as $key => $line) {
			$this->receivables[$id]['lines'][$key] = round(($this->receivables[$id]['lines'][$key] ?? 0.0) + $line, 2);
		}

		$this->movements[$id][] = ['date' => $date, 'amount' => $amount, 'lines' => $lines, 'carried' => $carried];

	}

	/**
	 * Ce que doivent à une créance reprise des lignes qui ne sont pas une part de la créance : celles d'un avoir, ou le solde de ce
	 * qui en reste. Ce qu'elles retirent d'une ligne en prend la part reprise. Un avoir peut retirer plus que ses propres lignes
	 * n'ont : la créance reprise y perd à hauteur de sa part dans ce qui reste alors. Des lignes ajoutées ne lui doivent rien.
	 */
	private static function getCarriedMove(array $receivable, array $lines): array {

		if($receivable['carried'] === []) {
			return [];
		}

		$left = array_sum(array_diff_key($receivable['lines'], [self::TO_CHECK => TRUE]));
		$leftCarried = array_sum($receivable['carried']);
		$carried = [];
		$exceeding = [];

		foreach(array_diff_key($lines, [self::TO_CHECK => TRUE]) as $key => $line) {

			$before = $receivable['lines'][$key] ?? 0.0;
			$taken = ($before * $line < 0.0) ? min(abs($line), abs($before)) * ($line <=> 0.0) : 0.0;

			$carried[$key] = ($taken !== 0.0) ? round($taken * (($receivable['carried'][$key] ?? 0.0) / $before), 2) : 0.0;
			$exceeding[$key] = min(round($line - $taken, 2), 0.0);

			$left += $taken;
			$leftCarried += $carried[$key];

		}

		$share = (round($left, 2) > 0.0) ? max(min(round($leftCarried, 2) / round($left, 2), 1.0), 0.0) : 0.0;

		foreach($exceeding as $key => $line) {
			$carried[$key] = round($carried[$key] + $line * $share, 2);
		}

		return $carried;

	}

	private static function getOpposite(array $lines): array {
		return array_map(fn(float $line) => -$line, $lines);
	}

	private function open(int $id): void {

		$order = $this->receivables[$id]['date'].'-'.str_pad($id, 9, '0', STR_PAD_LEFT);

		foreach($this->receivables[$id]['keys'] as $key) {

			if(isset($this->openReceivables[$key][$id])) {
				continue;
			}

			if(($this->openReceivables[$key] ?? []) !== [] and $this->openReceivables[$key][array_key_last($this->openReceivables[$key])] > $order) {
				$this->unsortedKeys[$key] = TRUE;
			}

			$this->openReceivables[$key][$id] = $order;

		}

	}

	/** Les créances encore dues sous ces clés à une date, de la plus ancienne à la plus récente. */
	private function getOpenReceivables(array $keys, string $date): \Generator {

		$orders = [];

		foreach($keys as $key) {

			$this->sortOpenReceivables($key);

			$orders = ($orders === []) ? $this->openReceivables[$key] ?? [] : $orders + ($this->openReceivables[$key] ?? []);

		}

		if(count($keys) > 1) {
			asort($orders);
		}

		foreach($orders as $id => $order) {

			if(substr($order, 0, 10) > $date) {
				return;
			}

			if($this->receivables[$id]['left'] > 0.0) {
				yield $id;
			}

		}

	}

	/** Retire de la tête les créances soldées, que rien ne relira : un nouveau montant les y remet (`move()`). */
	private function sortOpenReceivables(string $key): void {

		if(isset($this->unsortedKeys[$key])) {
			asort($this->openReceivables[$key]);
			unset($this->unsortedKeys[$key]);
		}

		while(($this->openReceivables[$key] ?? []) !== []) {

			$id = array_key_first($this->openReceivables[$key]);

			if($this->receivables[$id]['left'] > 0.0) {
				return;
			}

			unset($this->openReceivables[$key][$id]);

		}

	}

	/** @return array{0: float, 1: array<string, float>, 2: array<string, float>} le reste dû TTC à une date, son hors taxes, et ce que celui-ci doit à une créance reprise */
	private function getStateAt(int $id, string $date): array {

		$amount = 0.0;
		$lines = [];
		$carried = [];

		foreach($this->movements[$id] as $movement) {

			if($movement['date'] > $date) {
				continue;
			}

			$amount += $movement['amount'];

			foreach($movement['lines'] as $key => $line) {
				$lines[$key] = ($lines[$key] ?? 0.0) + $line;
			}

			foreach($movement['carried'] as $key => $line) {
				$carried[$key] = ($carried[$key] ?? 0.0) + $line;
			}

		}

		return [round($amount, 2), $lines, $carried];

	}

	/** Ce qu'un crédit a soldé, daté : le reste se lit à la fin de chaque exercice (`getCreditsAt()`). */
	private function useCredit(int $position, float $amount, string $date): void {
		$this->credits[$position]['left'] = round($this->credits[$position]['left'] - $amount, 2);
		$this->credits[$position]['uses'][] = ['date' => max($date, $this->credits[$position]['date']), 'amount' => $amount];
	}

	private function addCredit(string $type, Operation $eOperation, float $amount, ?array $reversal = NULL, ?int $receivableId = NULL, ?float $netShare = NULL, bool $isReversal = FALSE, bool $isPending = FALSE, array $chargeClasses = [], bool $isCash = FALSE, bool $isOwner = FALSE, ?int $extinguishedRank = NULL, bool $isUnproven = FALSE): void {

		$this->credits[] = [
			'type' => $type,
			'eOperation' => $eOperation,
			'customer' => self::getCustomer($eOperation),
			'date' => $eOperation['date'],
			'amount' => $amount,
			'left' => $amount,
			'uses' => [],
			'reversal' => $reversal,
			'receivableId' => $receivableId,
			'netShare' => $netShare,
			'isReversal' => $isReversal,
			'isPending' => $isPending,
			'toCheck' => ($type === self::CREDIT_PURCHASE) ? $amount : 0.0,
			'purchased' => 0.0,
			'chargeClasses' => $chargeClasses,
			// Attend-il le remboursement de sa vente, déjà payée, sans rien annuler de dû ?
			'isHeld' => FALSE,
			// L'avoir et le remboursement qui le rend ne changent rien, ensemble, à ce que le compte doit
			'isPaired' => FALSE,
			// Rend-il un avoir parmi d'autres du même montant, à d'autres taux ?
			'isGuessed' => FALSE,
			// Ce qu'un avoir a éteint de ventes d'un autre taux (`closeCancelled()`)
			'misplaced' => 0.0,
			'isCash' => $isCash,
			'isOwner' => $isOwner,
			// Le rang de la vente qu'une perte écrite éteint, que son client peut encore payer (`releasePending()`)
			'extinguishedRank' => $extinguishedRank,
			// Compte-t-il sans que rien ne dise que le client a payé ?
			'isUnproven' => $isUnproven,
		];

	}

	/**
	 * Les créances de chaque groupe lettré. Une lettre ne vaut que dans son exercice : derrière un à-nouveau, elle mène à
	 * la créance d'avant par ce que l'ouverture en a reporté (`LetteringLib::getOpeningKey()`).
	 */
	private function readLetterings(\Collection $cOperationThirdParty): void {

		foreach($this->receivables as $id => $receivable) {

			$key = self::getLetteringKey($receivable['eOperation']);

			if($key !== NULL) {
				$this->receivablesByLettering[$key][] = $id;
			}

		}

		foreach($cOperationThirdParty as $eOperation) {

			if($eOperation['isOpening'] and $eOperation['lettering'] !== NULL) {
				$key = self::getLetteringKey($eOperation);
				$this->receivablesByLettering[$key] = array_values(array_unique(array_merge($this->receivablesByLettering[$key] ?? [], $this->getCarriedReceivables($eOperation))));
			}

		}

	}

	/**
	 * Les créances qu'un à-nouveau reporte. Un numéro de pièce peut revenir d'une année à l'autre chez un même client : seule
	 * compte une vente d'avant l'ouverture, celle du montant reporté s'il y en a une. Sans le tiers que la vente porte, la pièce
	 * peut être celle d'un autre client : il n'en faut qu'une, du même montant.
	 */
	private function getCarriedReceivables(Operation $eOperation): array {

		$isBefore = fn(int $id) => $this->receivables[$id]['date'] < $eOperation['date'];
		$isSame = fn(int $id) => $this->receivables[$id]['left'] === $eOperation['amount'];

		$ids = array_filter($this->receivablesByOpening[LetteringLib::getOpeningKey($eOperation)] ?? [], $isBefore);
		$idsSame = array_filter($ids, $isSame);

		if($ids !== [] or $eOperation['thirdParty']->notEmpty()) {
			return ($idsSame === []) ? $ids : $idsSame;
		}

		$idsNamed = array_filter($this->receivablesByUnnamedOpening[self::getUnnamedOpeningKey($eOperation)] ?? [], fn(int $id) => ($isBefore($id) and $isSame($id)));

		return (count($idsNamed) === 1) ? $idsNamed : [];

	}

	private static function getUnnamedOpeningKey(Operation $eOperation): string {
		return $eOperation['accountLabel'].'-'.$eOperation['document'];
	}

	/**
	 * Solde les créances : les lettres et les pièces d'abord, quelle que soit la date, puis le reste, période par période.
	 */
	private function settle(): void {

		usort($this->credits, fn(array $credit1, array $credit2) => [$credit1['date'], $credit1['eOperation']['id']] <=> [$credit2['date'], $credit2['eOperation']['id']]);

		if(array_any($this->credits, fn(array $credit) => $credit['type'] === self::CREDIT_CANCELLATION)) {
			$this->sold = array_map(fn(array $receivable) => ['amount' => $receivable['left'], 'lines' => $this->getAccountLines($receivable['lines'])], $this->receivables);
		}

		// Une vente écrite en plusieurs lignes n'a son montant qu'une fois toutes lues
		foreach($this->receivables as $id => $receivable) {
			$this->receivables[$id]['amount'] = $receivable['left'];
		}

		// Passée au 416, elle n'y est due qu'une fois soldée au 411
		foreach($this->credits as $credit) {
			if($credit['type'] === self::CREDIT_TRANSFER) {
				$this->receivables[$credit['receivableId']]['amount'] = round($this->receivables[$credit['receivableId']]['amount'] + $credit['amount'], 2);
			}
		}

		foreach(array_keys($this->credits) as $position) {
			$this->settleByPiece($position);
		}

		$this->payPurchases();
		$this->nameRefunds();
		$this->holdRefunded();
		$this->cancelByAmount();
		$this->settleNamedByAmount();
		$this->settleCash();

		$this->settleByAmount();

		$position = 0;
		$this->startDate = $this->cFinancialYear->first()['startDate'];

		foreach($this->getPeriods() as ['startDate' => $startDate, 'endDate' => $endDate, 'isReset' => $isReset]) {

			if($isReset) {
				$this->forgetBefore($startDate);
			}

			$this->gatherCollective($startDate, $endDate, $startDate);

			while($position < count($this->credits) and $this->credits[$position]['date'] <= $endDate) {
				if($this->credits[$position]['left'] > 0.0) {
					$this->settleCredit($position, $endDate);

					// Une vente redevient due, ou passe à ce compte : un règlement sans nom peut la payer dans l'année
					if(in_array($this->credits[$position]['type'], [self::CREDIT_REFUND, self::CREDIT_TRANSFER], TRUE) and isset($this->unnamedDates[$this->startDate])) {
						$this->gatherCollective($startDate, $endDate, $this->credits[$position]['date']);
					}
				}
				$position++;
			}

			// Un remboursement de l'année a pu rendre une vente due
			$this->gatherCollective($startDate, $endDate, NULL);

			// Une avance précède sa facture : elle solde ce que l'année a laissé dû
			foreach($this->creditsPending as $positionPending) {
				if($this->isSettledByYear($this->credits[$positionPending])) {
					$this->settleByReceivables($positionPending, $this->getOpenReceivables($this->getPaidKeys($this->credits[$positionPending]), $endDate));
				}
			}

			$this->compensate($endDate);

			$this->creditsPending = array_values(array_filter($this->creditsPending, fn(int $positionPending) => $this->credits[$positionPending]['left'] > 0.0));

		}

		$this->releasePending();

	}

	/** Où ce crédit cherche ce qu'il solde. Celui que rien ne nomme prend dans la part libre de tout son compte (`gatherCollective()`). */
	private function getPaidKeys(array $credit): array {

		if(self::isUnnamed($credit) and isset($this->unnamedDates[$this->startDate][self::getMixedKey($credit['eOperation'])])) {
			return [self::getFreeKey(self::getMixedKey($credit['eOperation']))];
		}

		return self::getCustomerKeys($credit['eOperation']);

	}

	private static function getFreeKey(string $accountKey): string {
		return $accountKey.'-free';
	}

	/**
	 * Sur un compte à plusieurs clients, le règlement nommé d'un payeur qui n'y a pas de vente est d'abord celui de la vente sans nom
	 * de son montant, déjà écrite. Un client qui a des ventes fait de même quand il ne doit rien ce jour-là et qu'aucune de ses
	 * ventes à venir n'a ce montant. Il peut y avoir plusieurs ventes de ce montant, à condition que leur hors taxes soit le même. Un
	 * règlement sans nom du montant de ce qu'il doit l'a sans doute déjà payé.
	 *
	 * L'avoir et la perte au nom d'un client éteignent de même la vente sans nom de leur montant, sauf quand un règlement sans nom a pu
	 * la payer, ou quand le client a une vente de ce montant. S'il en a une plus grosse, le crédit peut n'en être qu'une part : il est à
	 * vérifier (`isPartOfSale()`).
	 */
	private function settleNamedByAmount(): void {

		foreach($this->getMovements() as ['movements' => $movements]) {

			if(
				array_any($movements, fn(array $movement) => ($movement['id'] !== NULL and $movement['thirdPartyId'] === 0)) === FALSE or
				array_any($movements, fn(array $movement) => ($movement['amount'] < 0.0 and self::isUnnamed($this->credits[$movement['position']]) === FALSE)) === FALSE
			) {
				continue;
			}

			$owed = [['owed' => [], 'advance' => 0.0]];
			$coming = [];
			$idsUnnamed = [];
			$idsPaid = [];

			foreach($movements as $movement) {
				if($movement['id'] !== NULL) {
					$coming[$movement['thirdPartyId']][$movement['id']] = $movement['amount'];
				}
			}

			foreach($movements as ['thirdPartyId' => $thirdPartyId, 'amount' => $amount, 'id' => $id, 'position' => $position]) {

				if($position !== NULL and self::isUnnamed($this->credits[$position])) {

					// Il a pu solder une vente de son montant : une vente sans nom, sinon la plus ancienne, quel que soit son client
					$idsSame = array_diff(array_merge(...array_map(fn(array $customer) => array_keys($customer['owed'], -$amount, TRUE), array_values($owed))), $idsUnnamed);
					usort($idsSame, fn(int $id1, int $id2) => [$this->receivables[$id1]['eOperation']['thirdParty']->notEmpty(), $this->receivables[$id1]['date'], $id1] <=> [$this->receivables[$id2]['eOperation']['thirdParty']->notEmpty(), $this->receivables[$id2]['date'], $id2]);
					$idUnnamed = array_first($idsSame);

					if($idUnnamed !== NULL) {
						$idsUnnamed[] = $idUnnamed;
						continue;
					}

					// Ou rendre à la banque ce qu'elle avait remboursé
					$thirdPartyIdRepaid = array_find_key($owed, fn(array $customer) => $customer['advance'] === $amount);

					if($thirdPartyIdRepaid !== NULL) {
						$owed[$thirdPartyIdRepaid]['advance'] = 0.0;
					}

					continue;

				}

				$owed[$thirdPartyId] ??= ['owed' => [], 'advance' => 0.0];

				if($id !== NULL) {

					$owed[$thirdPartyId] = self::addOwed($owed[$thirdPartyId], $id, $amount);
					unset($coming[$thirdPartyId][$id]);

				} else if($amount > 0.0) {

					$owed[$thirdPartyId]['advance'] = round($owed[$thirdPartyId]['advance'] - $amount, 2);

				} else {

					$isReceipt = ($this->credits[$position]['type'] === self::CREDIT_RECEIPT);

					// Un avoir ou une perte du montant exact d'une vente sans nom n'est pas une part de celle que son client doit
					$isPayer = ($thirdPartyId === 0 or (
						($isReceipt ? array_diff(array_keys($owed[$thirdPartyId]['owed']), $idsUnnamed) === [] : in_array(-$amount, $owed[$thirdPartyId]['owed'], TRUE) === FALSE) and
						$owed[$thirdPartyId]['advance'] >= 0.0 and
						in_array(-$amount, $coming[$thirdPartyId] ?? [], TRUE) === FALSE
					));

					$ids = $isPayer ? $this->getUnnamedSales(array_keys($owed[0]['owed'], -$amount, TRUE), $this->credits[$position], $owed[$thirdPartyId]['owed'], $idsUnnamed, $idsPaid[$thirdPartyId] ?? []) : [];

					// Il peut n'être qu'une part d'une vente de ce client : sans remboursement, rien ne le dit (`refund()`)
					if($isReceipt === FALSE and $ids !== [] and $this->isPartOfSale($this->credits[$position], $owed[$thirdPartyId]['owed'], $idsPaid[$thirdPartyId] ?? [])) {
						$this->credits[$position]['toCheck'] = -$amount;
						$ids = [];
					}

					$idPaid = ($ids === []) ? NULL : $this->getOnlySale($ids, $this->credits[$position]);

					if($idPaid !== NULL) {
						unset($owed[0]['owed'][$idPaid]);

						if($isReceipt) {
							$idsPaid[$thirdPartyId][] = $idPaid;
						}

						$this->settleByReceivables($position, [$idPaid]);
					} else {
						$owed[$thirdPartyId] = $this->payOwed($owed[$thirdPartyId], -$amount);
					}

				}

			}

		}

	}

	/** Parmi ces ventes sans nom, celles que ce crédit nommé peut solder. Un avoir ou une perte laisse celles qu'un règlement sans nom a pu payer. */
	private function getUnnamedSales(array $ids, array $credit, array $owed, array $idsUnnamed, array $idsPaid): array {

		if($credit['type'] === self::CREDIT_RECEIPT) {
			return $ids;
		}

		if(in_array($credit['type'], [self::CREDIT_CANCELLATION, self::CREDIT_LOSS], TRUE) === FALSE) {
			return [];
		}

		$ids = array_diff($ids, $idsUnnamed);

		$isLoss = ($credit['type'] === self::CREDIT_LOSS);
		$isOwn = array_any($this->getCustomerSales($credit, $idsPaid), fn(array $receivable, int $id) => ($receivable['amount'] === $credit['left'] and ($isLoss === FALSE or isset($owed[$id]))));

		if($isOwn) {
			return [];
		}

		return $isLoss ? $ids : $this->getCancelledSales($ids, $credit);

	}

	/**
	 * Cet avoir ou cette perte peut-il n'être qu'une part d'une vente de son client ? Une perte, de ce qu'il doit encore ; un avoir, de
	 * toute vente au même taux.
	 */
	private function isPartOfSale(array $credit, array $owed, array $idsPaid): bool {

		return array_any($this->getCustomerSales($credit, $idsPaid), fn(array $receivable, int $id) => (
			$receivable['amount'] > $credit['left'] and
			(($credit['type'] === self::CREDIT_LOSS) ? isset($owed[$id]) : self::haveSeveralRates([['left' => $credit['left'], 'lines' => $credit['reversal']['lines']], ['left' => $this->sold[$id]['amount'], 'lines' => $this->sold[$id]['lines']]]) === FALSE)
		));

	}

	/** Les ventes de ce client avant ce crédit : les siennes, et celles que rien ne nomme et qu'il a payées. */
	private function getCustomerSales(array $credit, array $idsPaid): array {

		return array_filter($this->receivables, fn(array $receivable, int $id) => (
			$receivable['date'] <= $credit['date'] and
			(in_array($id, $idsPaid, TRUE) or ($receivable['customer'] !== NULL and self::isSameCustomer($credit['customer'], $receivable['customer'])))
		), ARRAY_FILTER_USE_BOTH);

	}

	/**
	 * Un règlement que rien ne nomme est d'abord celui de la vente de son montant, nommée ou non, déjà écrite et que les règlements
	 * nommés laissent à payer (`readFree()`). Il peut y en avoir plusieurs, à condition que leur hors taxes soit le même. Chaque compte
	 * se relit donc dans l'ordre des dates, avec ce que chaque client doit encore ce jour-là, et un règlement sans nom d'un autre
	 * montant y prend les plus anciennes.
	 */
	private function settleByAmount(): void {

		$isUnnamedByAccount = [];

		foreach($this->credits as $credit) {
			if($credit['left'] > 0.0 and $credit['type'] !== self::CREDIT_REFUND and self::isUnnamed($credit)) {
				$isUnnamedByAccount[self::getMixedKey($credit['eOperation'])] = TRUE;
			}
		}

		if($isUnnamedByAccount === []) {
			return;
		}

		foreach($this->getMovements() as ['startDate' => $startDate, 'accountKey' => $accountKey, 'movements' => $movements]) {

			if(isset($isUnnamedByAccount[$accountKey]) === FALSE) {
				continue;
			}

			$free = $this->readFree($movements);
			$left = array_map(fn() => 0.0, $free);
			$customers = array_map(fn() => ['owed' => [], 'advance' => 0.0], $free);
			$settled = $left;
			$paidIds = [];
			$settledIds = [];
			$settledPositions = [];
			$advance = 0.0;
			$ids = array_filter(array_column($movements, 'id'), fn(?int $id) => $id !== NULL);
			$named = $this->getNamedMovements($movements);

			foreach($movements as ['date' => $date, 'thirdPartyId' => $thirdPartyId, 'amount' => $amount, 'id' => $id, 'position' => $position]) {

				if($position === NULL or $amount > 0.0 or self::isUnnamed($this->credits[$position]) === FALSE) {

					// La banque rend d'abord ce qui attendait une vente
					if($id === NULL and $amount > 0.0 and $thirdPartyId === 0) {
						$givenBack = min($advance, $amount);
						$advance = round($advance - $givenBack, 2);
						$amount = round($amount - $givenBack, 2);
						$settled[0] = round($settled[0] + $givenBack, 2);
					}

					// Une masse au taux moyen entamerait la vente que ce client paie en entier (`gather()`)
					$idWhole = ($position !== NULL and $amount < 0.0) ? $this->settleWholeSale($position, array_keys($customers[$thirdPartyId]['owed'], -$amount, TRUE)) : NULL;

					if($idWhole !== NULL) {
						unset($customers[$thirdPartyId]['owed'][$idWhole]);
						$paidIds[] = $idWhole;
						$settledIds[] = $idWhole;
						$settledPositions[] = $position;
					} else {
						$customers[$thirdPartyId] = $this->follow($customers[$thirdPartyId], $id, $amount, $paidIds);
					}

					$left[$thirdPartyId] = max($free[$thirdPartyId]['lowest'][$date], 0.0);

					continue;

				}

				$credit = $this->credits[$position];

				if($credit['isHeld']) {
					continue;
				}

				$advance = $this->payOldest($customers, $left, $settled, $advance);

				$idPaid = ($credit['type'] === self::CREDIT_CANCELLATION) ?
					$this->getUnnamedCancelledSale(array_diff($ids, $paidIds), $named, $customers, $free, $left, $settled, $credit) :
					$this->getUnnamedSale($customers, $free, $left, $settled, $credit);

				if($idPaid === NULL and $credit['type'] === self::CREDIT_CANCELLATION and $this->holdPaidSale($position, $accountKey, $startDate, $paidIds)) {
					continue;
				}

				if($idPaid === NULL) {
					$this->unnamedDates[$startDate][$accountKey] ??= $date;
					$advance = $this->payOldest($customers, $left, $settled, round($advance - $amount, 2));
					continue;
				}

				$thirdPartyIdPaid = $this->receivables[$idPaid]['thirdPartyId'] ?? 0;

				// Le reste d'une vente entamée n'est pas son montant (`getPaidSales()`) : il peut aussi payer une partie de celle d'un autre
				$isEstimated = (
					$this->receivables[$idPaid]['amount'] !== $credit['left'] and
					$this->hasSeveralRates(array_merge(...array_map(fn(array $customer) => array_keys($customer['owed']), array_values($customers))))
				);

				$settled[$thirdPartyIdPaid] = round($settled[$thirdPartyIdPaid] - $amount, 2);

				// Le client en paie peut-être une à venir à la place : la vente est prise le jour où il en laisse autant
				$dateTaken = array_find_key($free[$thirdPartyIdPaid]['lowest'], fn(float $lowest, string $dateLowest) => (
					$dateLowest >= $this->receivables[$idPaid]['date'] and
					$lowest >= $settled[$thirdPartyIdPaid]
				)) ?? array_key_last($free[$thirdPartyIdPaid]['lowest']);

				$free[$thirdPartyIdPaid]['taken'][] = ['date' => $dateTaken, 'amount' => -$amount];
				$paidIds[] = $idPaid;

				// Ce qui avait commencé à payer la vente annulée passe aux autres ventes de son client
				$paid = round(-$amount - ($customers[$thirdPartyIdPaid]['owed'][$idPaid] ?? 0.0), 2);
				unset($customers[$thirdPartyIdPaid]['owed'][$idPaid]);

				if($paid > 0.0) {
					$customers[$thirdPartyIdPaid] = $this->payOwed($customers[$thirdPartyIdPaid], $paid);
				}

				// Une vente que la banque a rendue est due de nouveau
				$this->receivables[$idPaid]['isDoubtful'] = array_any($customers, fn(array $customer, int $thirdPartyIdOwed) => (
					($customer['owed'] !== [] or $customer['advance'] < 0.0) and
					round($left[$thirdPartyIdOwed] - $settled[$thirdPartyIdOwed], 2) > 0.0
				));

				$this->settleByReceivables($position, [$idPaid], isEstimated: $isEstimated);

			}

			// La vente payée en entier et son règlement ne laissent plus rien à prendre entre leurs deux dates
			$freeLeft = $this->readFree(array_filter($movements, fn(array $movement) => (
				in_array($movement['id'], $settledIds, TRUE) === FALSE and
				in_array($movement['position'], $settledPositions, TRUE) === FALSE
			)));

			foreach($freeLeft as $thirdPartyId => $customer) {
				$freeLeft[$thirdPartyId] = self::withoutTaken(['taken' => $free[$thirdPartyId]['taken']] + $customer);
			}

			$this->free[$startDate][$accountKey] = $freeLeft;

		}

	}

	/**
	 * Solde la vente que le règlement d'un client connu paie en entier, et rend laquelle.
	 *
	 * @param list<int> $ids Les ventes que son client doit encore pour le montant de ce règlement, de la plus ancienne à la plus récente
	 */
	private function settleWholeSale(int $position, array $ids): ?int {

		$credit = $this->credits[$position];

		if(in_array($credit['type'], [self::CREDIT_RECEIPT, self::CREDIT_COMPENSATION, self::CREDIT_TRANSFER], TRUE) === FALSE) {
			return NULL;
		}

		$ids = array_filter($ids, fn(int $id) => $this->receivables[$id]['amount'] === $credit['left']);

		if($ids === []) {
			return NULL;
		}

		$id = array_first($ids);

		$this->settleByReceivables($position, [$id], isEstimated: $this->hasSeveralRates($ids));

		return $id;

	}

	/**
	 * Ce que chaque client laisse à payer aux règlements que rien ne nomme : le moins qu'il doive d'une date à la fin, ses règlements à
	 * venir compris. Au-delà, un règlement sans nom prendrait une vente que son client paie le mois suivant, et ce client passerait à
	 * vérifier. Les ventes sans nom sont sous la clé 0, avec ceux qui en paient.
	 *
	 * @return array<int, array{lowest: array<string, float>, last: float, refunds: list<string>, credits: list<array>, taken: list<array>, gathered: float}>
	 */
	private function readFree(array $movements): array {

		$movements = array_filter($movements, fn(array $movement) => ($movement['amount'] > 0.0 or self::isUnnamed($this->credits[$movement['position']]) === FALSE));

		$free = [];

		foreach($movements as ['date' => $date, 'thirdPartyId' => $thirdPartyId, 'amount' => $amount, 'position' => $position]) {

			$free[$thirdPartyId] ??= ['lowest' => [], 'last' => 0.0, 'refunds' => [], 'credits' => [], 'taken' => [], 'gathered' => 0.0];

			$free[$thirdPartyId]['last'] = $free[$thirdPartyId]['lowest'][$date] = round($free[$thirdPartyId]['last'] + $amount, 2);

			if($position !== NULL and $amount > 0.0) {
				$free[$thirdPartyId]['refunds'][] = $date;
			} else if($amount < 0.0) {
				$free[$thirdPartyId]['credits'][] = ['date' => $date, 'amount' => -$amount];
			}

		}

		foreach($free as $thirdPartyId => ['lowest' => $balances, 'last' => $lowest]) {
			foreach(array_reverse($balances) as $date => $balance) {
				$free[$thirdPartyId]['lowest'][$date] = $lowest = min($lowest, $balance);
			}
		}

		return $free;

	}

	/** Ce qu'un client laisse à payer sans les ventes déjà soldées : une vente à venir déjà prise ne laisse rien à prendre avant elle. */
	private static function withoutTaken(array $free): array {

		$lowest = INF;

		foreach(array_reverse($free['lowest']) as $date => $amount) {
			$taken = array_sum(array_column(array_filter($free['taken'], fn(array $taken) => $taken['date'] <= $date), 'amount'));
			$free['lowest'][$date] = $lowest = min($lowest, round($amount - $taken, 2));
		}

		return $free;

	}

	/** Paie les ventes les plus anciennes, dans la limite de ce que chaque client laisse à payer, et rend ce qui attend la suivante. */
	private function payOldest(array &$customers, array $left, array &$settled, float $amount): float {

		while($amount > 0.0) {

			$idOldest = NULL;

			foreach($customers as $thirdPartyId => $customer) {

				$id = array_key_first($customer['owed']);

				if(
					$id !== NULL and
					round($left[$thirdPartyId] - $settled[$thirdPartyId], 2) > 0.0 and
					($idOldest === NULL or $this->receivables[$id]['date'] < $this->receivables[$idOldest]['date'])
				) {
					$idOldest = $id;
					$thirdPartyIdOldest = $thirdPartyId;
				}

			}

			if($idOldest === NULL) {
				break;
			}

			$paid = round(min($amount, $customers[$thirdPartyIdOldest]['owed'][$idOldest], $left[$thirdPartyIdOldest] - $settled[$thirdPartyIdOldest]), 2);

			$amount = round($amount - $paid, 2);
			$settled[$thirdPartyIdOldest] = round($settled[$thirdPartyIdOldest] + $paid, 2);
			$customers[$thirdPartyIdOldest]['owed'][$idOldest] = round($customers[$thirdPartyIdOldest]['owed'][$idOldest] - $paid, 2);

			if($customers[$thirdPartyIdOldest]['owed'][$idOldest] <= 0.0) {
				unset($customers[$thirdPartyIdOldest]['owed'][$idOldest]);
			}

		}

		return $amount;

	}

	/**
	 * La vente que paie un règlement sans nom de son montant, ou NULL. Un client qui verse ensuite ce montant paie peut-être d'avance
	 * une vente à venir : à défaut d'une autre, ce qu'il doit à la fin suffit donc, puisque ses règlements trouvent tous leur vente.
	 */
	private function getUnnamedSale(array $customers, array $free, array $left, array $settled, array $credit): ?int {

		if($credit['isPending'] or in_array($credit['type'], [...self::CREDITS_OF_A_SALE, self::CREDIT_OTHER], TRUE) === FALSE) {
			return NULL;
		}

		$idsOwed = array_filter(array_map(fn(array $customer) => array_keys($customer['owed'], $credit['left'], TRUE), $customers));

		$ids = array_filter($idsOwed, fn(int $thirdPartyId) => round($left[$thirdPartyId] - $settled[$thirdPartyId], 2) >= $credit['left'], ARRAY_FILTER_USE_KEY);

		if($ids === []) {
			$ids = array_filter($idsOwed, fn(int $thirdPartyId) => round($free[$thirdPartyId]['last'] - $settled[$thirdPartyId], 2) >= $credit['left'], ARRAY_FILTER_USE_KEY);
		}

		return $this->getOnlySale(array_merge(...array_values($ids)), $credit);

	}

	/**
	 * La vente qu'annule un avoir sans nom, ou NULL. Un client qui n'en a payé qu'une partie a pu payer une vente à venir : ce qu'il
	 * doit à la fin suffit alors, comme pour un règlement (`getUnnamedSale()`). À défaut, celle que rien n'a commencé à payer.
	 *
	 * @param list<int> $ids Les ventes du compte qu'aucun règlement de leur montant n'a payées
	 * @param array<int, array> $named Ce que chaque client doit et ce qui le solde, sans ce que rien ne nomme
	 */
	private function getUnnamedCancelledSale(array $ids, array $named, array $customers, array $free, array $left, array $settled, array $credit): ?int {

		$ids = $this->getCancelledSales($ids, $credit);
		$getLeft = fn(int $id, array $lefts) => round($lefts[$this->receivables[$id]['thirdPartyId'] ?? 0] - $settled[$this->receivables[$id]['thirdPartyId'] ?? 0], 2);
		$lasts = [];

		foreach($ids as $id) {
			$lasts[$this->receivables[$id]['thirdPartyId'] ?? 0] ??= self::getLastBalance($named[$this->receivables[$id]['thirdPartyId'] ?? 0], $credit['date']);
		}

		$idsOwed = array_filter($ids, fn(int $id) => ($customers[$this->receivables[$id]['thirdPartyId'] ?? 0]['owed'][$id] ?? 0.0) === $credit['left']);

		return
			array_last(array_filter($idsOwed, fn(int $id) => $getLeft($id, $left) >= $credit['left'])) ??
			array_last(array_filter($ids, fn(int $id) => $getLeft($id, $lasts) >= $credit['left'])) ??
			array_last($idsOwed);

	}

	/** Ce que chaque client doit et ce qui le solde, sans les règlements et les avoirs que rien ne nomme. */
	private function getNamedMovements(array $movements): array {

		$named = [];

		foreach($movements as $movement) {
			if($movement['amount'] > 0.0 or self::isUnnamed($this->credits[$movement['position']]) === FALSE) {
				$named[$movement['thirdPartyId']][] = $movement;
			}
		}

		return $named;

	}

	/**
	 * Les ventes que cet avoir peut annuler, de la plus ancienne à la plus récente : déjà écrites, de son montant, au même hors taxes et
	 * aux mêmes comptes. Laquelle il annule ne change donc pas les recettes.
	 */
	private function getCancelledSales(array $ids, array $credit): array {

		$lines = $this->getAccountLines($credit['reversal']['lines']);

		$ids = array_filter($ids, fn(int $id) => (
			$this->receivables[$id]['date'] <= $credit['date'] and
			$this->receivables[$id]['left'] === $credit['left'] and
			$this->getAccountLines($this->receivables[$id]['lines']) === $lines
		));

		usort($ids, fn(int $id1, int $id2) => [$this->receivables[$id1]['date'], $id1] <=> [$this->receivables[$id2]['date'], $id2]);

		return $ids;

	}

	/**
	 * Met en attente l'avoir sans nom d'une vente déjà payée, jusqu'à ce que la banque le rende, et dit s'il l'a fait. La vente payée en
	 * partie le laisse réduire ce que le compte doit. Sans aucune vente de son montant, il est à vérifier.
	 *
	 * @param list<int> $paidIds Les ventes payées pour leur montant
	 */
	private function holdPaidSale(int $position, string $accountKey, string $startDate, array $paidIds): bool {

		$credit = $this->credits[$position];
		$sold = ['amount' => $credit['left'], 'lines' => $this->getAccountLines($credit['reversal']['lines'])];

		$ids = array_filter(array_keys($this->sold, $sold, TRUE), fn(int $id) => (
			$this->receivables[$id]['isCancelled'] === FALSE and
			$this->receivables[$id]['isAdvance'] === FALSE and
			$this->receivables[$id]['date'] >= $startDate and
			$this->receivables[$id]['date'] <= $credit['date'] and
			self::getMixedKey($this->receivables[$id]['eOperation']) === $accountKey
		));

		if($ids === []) {
			$this->credits[$position]['toCheck'] = $credit['left'];
			return FALSE;
		}

		$isPaid = fn(int $id) => ($this->receivables[$id]['left'] === 0.0 or in_array($id, $paidIds, TRUE));
		$idPaid = array_find($ids, $isPaid);

		$this->receivables[$idPaid ?? $ids[array_key_first($ids)]]['isCancelled'] = TRUE;

		if($idPaid === NULL) {
			return FALSE;
		}

		// Rien ne dit encore s'il a été rendu (`refund()`)
		$this->credits[$position]['isHeld'] = TRUE;
		$this->credits[$position]['toCheck'] = $credit['left'];

		return TRUE;

	}

	/** Le hors taxes par compte de vente, quel que soit l'exercice. */
	private function getAccountLines(array $lines): array {

		$accountLines = [];

		foreach($lines as $key => $line) {
			$accountLabel = $this->accounts[$key]['accountLabel'] ?? $key;
			$accountLines[$accountLabel] = round(($accountLines[$accountLabel] ?? 0.0) + $line, 2);
		}

		$accountLines = array_filter($accountLines, fn(float $line) => $line !== 0.0);
		ksort($accountLines);

		return $accountLines;

	}

	/**
	 * Un remboursement que rien ne nomme rend l'avoir de son montant qui l'attend sur ce compte, seul ou tous équivalents : il est donc
	 * au client de cet avoir. À des taux différents, le plus ancien est rendu, et son taux est estimé (`refund()`).
	 */
	private function nameRefunds(): void {

		$getKey = fn(array $credit) => self::getMixedKey($credit['eOperation']).' '.$credit['left'];

		$refunds = array_filter($this->credits, fn(array $credit) => ($credit['type'] === self::CREDIT_REFUND and $credit['purchased'] === 0.0 and self::isUnnamed($credit)));
		$refundKeys = array_fill_keys(array_map($getKey, $refunds), TRUE);
		$positionsByKey = [];

		foreach($this->credits as $position => $credit) {
			if($credit['type'] === self::CREDIT_CANCELLATION and isset($refundKeys[$getKey($credit)]) and (self::isUnnamed($credit) or $this->isWaiting($credit))) {
				$positionsByKey[$getKey($credit)][$position] = $this->getAccountLines($credit['reversal']['lines']);
			}
		}

		// L'avoir qu'un remboursement au nom de son client rend n'est plus à prendre
		foreach($this->credits as $credit) {

			if($credit['type'] !== self::CREDIT_REFUND or self::isUnnamed($credit) or isset($positionsByKey[$getKey($credit)]) === FALSE) {
				continue;
			}

			$positionNamed = array_find_key($positionsByKey[$getKey($credit)], fn(array $lines, int $positionNote) => (
				$this->credits[$positionNote]['date'] <= $credit['date'] and
				self::isSameCustomer($credit['customer'], $this->credits[$positionNote]['customer'])
			));

			if($positionNamed !== NULL) {
				unset($positionsByKey[$getKey($credit)][$positionNamed]);
			}

		}

		foreach($refunds as $position => $credit) {

			$notes = array_filter($positionsByKey[$getKey($credit)] ?? [], fn(int $positionNote) => $this->credits[$positionNote]['date'] <= $credit['date'], ARRAY_FILTER_USE_KEY);

			$this->credits[$position]['isGuessed'] = (count(array_unique($notes, SORT_REGULAR)) > 1);

			$positionRefunded = array_find(array_keys($notes), fn(int $positionNote) => self::isUnnamed($this->credits[$positionNote]) === FALSE);

			if($positionRefunded === NULL) {
				continue;
			}

			unset($positionsByKey[$getKey($credit)][$positionRefunded]);

			$eOperation = $credit['eOperation'];
			$eOperation['eThirdPartyCustomer'] = $this->credits[$positionRefunded]['eOperation']['eThirdPartyCustomer'];
			$eOperation['eThirdPartyPayer'] = $this->credits[$positionRefunded]['eOperation']['eThirdPartyPayer'];
			$this->credits[$position]['customer'] = self::getCustomer($eOperation);

		}

	}

	/** Un avoir nommé attend son remboursement quand son client a payé ce montant, ou ne doit aucune vente qu'il annulerait. */
	private function isWaiting(array $credit): bool {

		return (
			array_any($this->credits, fn(array $creditOther) => (
				$creditOther['type'] === self::CREDIT_RECEIPT and
				$creditOther['left'] === $credit['left'] and
				$creditOther['date'] <= $credit['date'] and
				self::isSameCustomer($credit['customer'], $creditOther['customer'])
			)) or
			$this->getCancelledSales(iterator_to_array($this->getOpenReceivables($credit['customer']['keys'], $credit['date']), FALSE), $credit) === []
		);

	}

	/**
	 * L'avoir que la banque rend ensuite pour son montant, et qu'un règlement de ce montant précède, est celui d'une vente payée : il
	 * n'annule rien de ce qui est dû, et attend ce remboursement (`refund()`). Chaque remboursement et chaque règlement ne servent qu'une fois.
	 */
	private function holdRefunded(): void {

		$positionsUsed = [];

		foreach($this->credits as $position => $credit) {

			if($credit['type'] !== self::CREDIT_CANCELLATION or $credit['left'] <= 0.0) {
				continue;
			}

			$positionRefund = array_find_key($this->credits, fn(array $creditOther, int $positionOther) => (
				$creditOther['type'] === self::CREDIT_REFUND and
				$creditOther['purchased'] === 0.0 and
				$creditOther['left'] === $credit['left'] and
				$creditOther['date'] >= $credit['date'] and
				in_array($positionOther, $positionsUsed, TRUE) === FALSE and
				self::getRefundable($creditOther['eOperation'], [$credit]) !== []
			));

			if($positionRefund === NULL) {
				continue;
			}

			$positionReceipt = array_find_key($this->credits, fn(array $creditOther, int $positionOther) => (
				$creditOther['type'] === self::CREDIT_RECEIPT and
				$creditOther['left'] === $credit['left'] and
				$creditOther['date'] <= $credit['date'] and
				in_array($positionOther, $positionsUsed, TRUE) === FALSE and
				self::isOtherCustomer($credit['customer'], $creditOther['customer']) === FALSE and
				self::getMixedKey($credit['eOperation']) === self::getMixedKey($creditOther['eOperation'])
			));

			if($positionReceipt === NULL) {
				continue;
			}

			array_push($positionsUsed, $positionRefund, $positionReceipt);

			$this->credits[$position]['isHeld'] = TRUE;
			$this->credits[$position]['isPaired'] = TRUE;
			$this->credits[$positionRefund]['isPaired'] = TRUE;
			$this->paired[$position] = $credit;

		}

	}

	/**
	 * L'avoir d'un client nommé annule la vente de son montant, et non la plus ancienne : celle-ci peut être à un autre taux, et son hors
	 * taxes ne serait plus dans aucune année. Une vente qu'un règlement de son montant a déjà payée ne s'annule plus, et l'avoir
	 * attend que la banque le rende. De même quand les règlements du client n'auraient plus tous une vente. Une vente sans nom se
	 * cherche ensuite (`settleNamedByAmount()`).
	 */
	private function cancelByAmount(): void {

		foreach($this->credits as $position => $credit) {

			if($credit['type'] !== self::CREDIT_CANCELLATION or $credit['left'] <= 0.0 or $credit['isHeld'] or self::isUnnamed($credit)) {
				continue;
			}

			$ids = iterator_to_array($this->getOpenReceivables($credit['customer']['keys'], self::DATE_LAST), FALSE);

			if($this->getCancelledSales($ids, $credit) === []) {
				continue;
			}

			// Rendue par la banque avant l'avoir, la vente est de nouveau due ce jour-là (`refund()`) : c'est celle-là qu'il annule
			if(array_any($this->credits, fn(array $creditOther) => (
				$creditOther['type'] === self::CREDIT_REFUND and
				$creditOther['left'] === $credit['left'] and
				$creditOther['date'] <= $credit['date'] and
				self::getRefundable($creditOther['eOperation'], [$credit]) !== []
			))) {
				continue;
			}

			$movements = array_map(fn(int $id) => ['date' => $this->receivables[$id]['date'], 'amount' => $this->receivables[$id]['left'], 'id' => $id], $ids);

			foreach($this->credits as $positionOther => $creditOther) {

				if($creditOther['left'] > 0.0 and array_intersect($credit['customer']['keys'], $creditOther['customer']['keys']) !== []) {
					$movements[] = [
						'date' => $creditOther['date'],
						'amount' => ($creditOther['type'] === self::CREDIT_REFUND) ? round($creditOther['left'] - $creditOther['purchased'], 2) : -$creditOther['left'],
						'id' => NULL,
						'position' => $positionOther,
					];
				}

			}

			if(self::getLastBalance($movements, $credit['date']) < 0.0) {
				continue;
			}

			usort($movements, fn(array $movement1, array $movement2) => [$movement1['date'], $movement1['amount'] < 0.0] <=> [$movement2['date'], $movement2['amount'] < 0.0]);

			$customer = ['owed' => [], 'advance' => 0.0];
			$paidIds = [];

			foreach($movements as $movement) {

				if(($movement['position'] ?? NULL) === $position) {
					break;
				}

				$customer = $this->follow($customer, $movement['id'], $movement['amount'], $paidIds);

			}

			$id = array_last($this->getCancelledSales(array_diff($ids, $paidIds), $credit));

			if($id !== NULL) {

				// Une vente semblable est payée, et celle-ci l'est en partie : rien ne dit laquelle il annule
				if(($customer['owed'][$id] ?? 0.0) < $credit['left'] and $this->hasSeveralRates($ids) and $this->getCancelledSales(array_intersect($ids, $paidIds), $credit) !== []) {
					$this->misplace($position, $credit['left']);
				}

				$this->settleByReceivables($position, [$id]);
			}

		}

	}

	/**
	 * Ce qu'un client doit à la fin, ou le jour où la banque lui rend quelque chose après cette date : elle lui rend ce que l'avoir laisse
	 * de trop, qui n'est ni une dette ni le règlement d'une vente à venir.
	 */
	private static function getLastBalance(array $movements, string $date): float {

		$isRefund = fn(array $movement) => ($movement['id'] === NULL and $movement['amount'] > 0.0 and $movement['date'] >= $date);

		$refunds = array_filter($movements, $isRefund);
		$movements = array_filter($movements, fn(array $movement) => $isRefund($movement) === FALSE);

		$balance = round(array_sum(array_column($movements, 'amount')), 2);

		if($refunds === []) {
			return $balance;
		}

		$dateRefund = min(array_column($refunds, 'date'));

		return min($balance, round(array_sum(array_column(array_filter($movements, fn(array $movement) => $movement['date'] <= $dateRefund), 'amount')), 2));

	}

	/**
	 * Ce qu'un client doit après une vente, un remboursement ou un règlement.
	 *
	 * @param list<int> $paidIds Les ventes payées pour leur montant, à compléter
	 */
	private function follow(array $customer, ?int $id, float $amount, array &$paidIds): array {

		if($id !== NULL) {

			if($customer['advance'] === $amount) {
				$paidIds[] = $id;
			}

			return self::addOwed($customer, $id, $amount);

		}

		if($amount >= 0.0) {
			$customer['advance'] = round($customer['advance'] - $amount, 2);
			return $customer;
		}

		if($customer['advance'] >= 0.0 or $this->getSameSale($customer['owed'], -$amount) !== NULL) {

			$idPaid = $this->getSameSale($customer['owed'], -$amount);

			if($idPaid !== NULL) {
				$paidIds[] = $idPaid;
			}

		}

		return $this->payOwed($customer, -$amount);

	}

	/**
	 * Ce que chaque compte à plusieurs clients doit et ce qui le solde, dans l'ordre, un crédit en moins : les ventes d'abord, le même
	 * jour. La clé 0 est celle de ce que rien ne nomme. Un livre des recettes coupe la suite : ce qui le précède n'y est plus dû.
	 *
	 * @return list<array{startDate: string, accountKey: string, movements: list<array{date: string, thirdPartyId: int, amount: float, id: ?int, position: ?int}>}>
	 */
	private function getMovements(): array {

		$startDates = array_reverse(array_column(array_filter($this->getPeriods(), fn(array $period, int $index) => ($index === 0 or $period['isReset']), ARRAY_FILTER_USE_BOTH), 'startDate'));

		$movements = [];

		foreach($this->receivables as $id => $receivable) {
			if($receivable['left'] > 0.0 and $receivable['isAdvance'] === FALSE and self::isCollectiveAccount($receivable['accountLabel'])) {
				$movements[] = ['eOperation' => $receivable['eOperation'], 'amount' => $receivable['left'], 'id' => $id, 'position' => NULL];
			}
		}

		foreach($this->credits as $position => $credit) {

			if($credit['isPaired']) {
				continue;
			}

			// Ce que la banque lui paie, il le doit de nouveau, sauf le prix de son achat
			$amount = ($credit['type'] === self::CREDIT_REFUND) ? round($credit['left'] - $credit['purchased'], 2) : -$credit['left'];

			if($amount !== 0.0 and self::isAdvance($credit['eOperation']['accountLabel']) === FALSE and self::isCollectiveAccount($credit['eOperation']['accountLabel'])) {
				$movements[] = ['eOperation' => $credit['eOperation'], 'amount' => $amount, 'id' => NULL, 'position' => $position];
			}

			// Ce qui passe d'un compte à l'autre est dû au second
			if($credit['left'] > 0.0 and $credit['type'] === self::CREDIT_TRANSFER) {

				$receivable = $this->receivables[$credit['receivableId']];

				if($receivable['isAdvance'] === FALSE and self::isCollectiveAccount($receivable['accountLabel'])) {
					$movements[] = ['eOperation' => $receivable['eOperation'], 'amount' => $credit['left'], 'id' => NULL, 'position' => $position];
				}

			}

		}

		usort($movements, fn(array $movement1, array $movement2) => [$movement1['eOperation']['date'], $movement1['amount'] < 0.0] <=> [$movement2['eOperation']['date'], $movement2['amount'] < 0.0]);

		$accounts = [];

		foreach($movements as ['eOperation' => $eOperation, 'amount' => $amount, 'id' => $id, 'position' => $position]) {

			$startDate = array_find($startDates, fn(string $startDate) => $startDate <= $eOperation['date']) ?? $startDates[array_key_last($startDates)];
			$accountKey = self::getMixedKey($eOperation);

			$accounts[$startDate.$accountKey] ??= ['startDate' => $startDate, 'accountKey' => $accountKey, 'movements' => []];
			$accounts[$startDate.$accountKey]['movements'][] = [
				'date' => $eOperation['date'],
				'thirdPartyId' => $eOperation['eThirdPartyCustomer']->empty() ? 0 : $eOperation['eThirdPartyCustomer']['id'],
				'amount' => $amount,
				'id' => $id,
				'position' => $position,
			];

		}

		return array_values($accounts);

	}

	private static function addOwed(array $customer, int $id, float $amount): array {

		$advance = max(min($customer['advance'], $amount), 0.0);

		$customer['advance'] = round($customer['advance'] - $advance, 2);

		if($amount > $advance) {
			$customer['owed'][$id] = round($amount - $advance, 2);
		}

		return $customer;

	}

	/** La vente de ce montant, avant celle dont il ne reste que ce montant (`getPaidSales()`). */
	private function getSameSale(array $owed, float $amount): ?int {

		$ids = array_keys($owed, $amount, TRUE);

		return array_find($ids, fn(int $id) => $this->receivables[$id]['amount'] === $amount) ?? array_first($ids);

	}

	/**
	 * Ce qu'un client verse paie la vente de ce montant. Sinon il couvre ce que la banque lui a rendu, puis les ventes les plus
	 * anciennes, et attend la suivante.
	 */
	private function payOwed(array $customer, float $left): array {

		// Une vente de ce montant passe avant celle que la banque a rendue
		$givenBack = ($this->getSameSale($customer['owed'], $left) === NULL) ? min(max(-$customer['advance'], 0.0), $left) : 0.0;
		$customer['advance'] = round($customer['advance'] + $givenBack, 2);
		$left = round($left - $givenBack, 2);

		if($left <= 0.0) {
			return $customer;
		}

		$id = $this->getSameSale($customer['owed'], $left);

		foreach(($id === NULL) ? array_keys($customer['owed']) : [$id] as $id) {

			$amount = min($left, $customer['owed'][$id]);
			$left = round($left - $amount, 2);
			$customer['owed'][$id] = round($customer['owed'][$id] - $amount, 2);

			if($customer['owed'][$id] <= 0.0) {
				unset($customer['owed'][$id]);
			}

			if($left <= 0.0) {
				break;
			}

		}

		$customer['advance'] = round($customer['advance'] + $left, 2);

		return $customer;

	}

	/**
	 * La vente de ce montant, ou NULL. De plusieurs ventes au même hors taxes et au même compte, laquelle est payée ne change pas les
	 * recettes : la plus récente, qui laisse les autres à un règlement écrit avant celui-ci.
	 */
	private function getOnlySale(array $ids, array $credit): ?int {

		$ids = array_filter($ids, fn(int $id) => ($this->receivables[$id]['thirdPartyId'] !== NULL or $this->receivables[$id]['left'] === $credit['left']));

		usort($ids, fn(int $id1, int $id2) => [$this->receivables[$id1]['date'], $id1] <=> [$this->receivables[$id2]['date'], $id2]);

		$compositions = array_unique(array_map(fn(int $id) => $this->getComposition($id, $credit['left']), $ids), SORT_REGULAR);

		if(count($compositions) !== 1) {
			return NULL;
		}

		return $ids[array_key_last($ids)];

	}

	/** Le hors taxes de ce montant d'une créance, par compte de vente : `lines` a une clé par exercice. */
	private function getComposition(int $id, float $amount): array {

		$composition = [];

		foreach($this->receivables[$id]['lines'] as $key => $line) {
			$composition[] = [$this->accounts[$key] ?? $key, round($line * $amount / $this->receivables[$id]['left'], 2)];
		}

		return $composition;

	}

	/**
	 * L'argent sorti de la caisse vers un compte de client, que la banque y reçoit ensuite pour le même montant, n'est pas une
	 * recette : une carte encaissée puis déposée a déjà compté à sa vente. Lu avant les règlements, que la clôture tombe ou non
	 * entre les deux. Une vente connue que le client doit encore passe d'abord, comme un règlement que la caisse lui rend.
	 */
	private function settleCash(): void {

		foreach($this->credits as $position => $credit) {

			if($credit['isCash'] === FALSE or $credit['purchased'] > 0.0 or $this->hasReceiptBefore($credit)) {
				continue;
			}

			$positionReceived = array_find_key($this->credits, fn(array $creditReceived, int $positionReceived) => (
				$creditReceived['type'] === self::CREDIT_RECEIPT and
				$creditReceived['left'] === $credit['left'] and
				$creditReceived['date'] >= $credit['date'] and
				$creditReceived['eOperation']['accountLabel'] === $credit['eOperation']['accountLabel'] and
				self::isOtherCustomer($credit['customer'], $creditReceived['customer']) === FALSE and
				$this->isOwedBefore($positionReceived) === FALSE
			));

			if($positionReceived === NULL) {
				continue;
			}

			$id = $this->createReceivable($credit['eOperation'], $credit['left'], [self::TO_CHECK => $credit['left']], keys: []);

			$this->addToCheck($credit['eOperation'], -$credit['left']);
			$this->settleByReceivables($positionReceived, [$id]);
			$this->credits[$position]['left'] = 0.0;

		}

	}

	/** La caisse rend-elle peut-être au client nommé ce qu'il a payé ? Sur un compte collectif, rien ne le dit. */
	private function hasReceiptBefore(array $credit): bool {

		return array_any($this->credits, fn(array $creditBefore) => (
			in_array($creditBefore['type'], [self::CREDIT_RECEIPT, self::CREDIT_CANCELLATION], TRUE) and
			$creditBefore['date'] <= $credit['date'] and
			self::isSameCustomer($credit['customer'], $creditBefore['customer'])
		));

	}

	/** Le compte de ce règlement doit-il encore des ventes, une fois soldées par ce qui le précède ? */
	private function isOwedBefore(int $position): bool {

		$credit = $this->credits[$position];
		$keys = self::getCustomerKeys($credit['eOperation']);
		$isUnnamed = self::isUnnamed($credit);
		$owed = 0.0;

		foreach($isUnnamed ? array_filter(array_keys($this->receivables), fn(int $id) => ($this->receivables[$id]['accountLabel'] === $credit['eOperation']['accountLabel'] and $this->receivables[$id]['date'] <= $credit['date'])) : $this->getOpenReceivables($keys, $credit['date']) as $id) {
			$owed += $this->receivables[$id]['left'] - ($this->receivables[$id]['lines'][self::TO_CHECK] ?? 0.0);
		}

		foreach(array_slice($this->credits, 0, $position) as $creditBefore) {
			if(in_array($creditBefore['type'], self::CREDITS_OF_A_SALE, TRUE) and ($isUnnamed ? $creditBefore['eOperation']['accountLabel'] === $credit['eOperation']['accountLabel'] : array_intersect($keys, $creditBefore['customer']['keys']) !== [])) {
				$owed -= $creditBefore['left'];
			}
		}

		return (round($owed, 2) > 0.0);

	}

	/**
	 * Ce que la banque paie au client est d'abord l'achat qu'on lui doit. Lu avant tout le reste : l'achat de décembre payé en
	 * janvier n'a rien compensé dans l'année. Le débit que son écriture n'explique pas, comme celui d'un compte d'attente,
	 * solde l'achat du même client sans que rien ne compte.
	 *
	 * Une année compte donc la compensation d'un achat que rien n'a payé, et la perd si la banque le paie plus tard, ou si le
	 * client paie la vente (`cancelCompensation()`) : la vente compte alors l'année où il la règle.
	 */
	private function payPurchases(): void {

		foreach($this->credits as $position => $credit) {
			if($credit['type'] === self::CREDIT_PURCHASE) {
				$this->creditsPending[] = $position;
			} else if($credit['type'] === self::CREDIT_REFUND) {
				$this->credits[$position]['purchased'] = $this->drawPending($credit['eOperation'], self::CREDIT_PURCHASE, $credit['left']);
			} else if($credit['type'] === self::CREDIT_SUPPLIER) {
				$this->drawPending($credit['eOperation'], self::CREDIT_PURCHASE, $credit['left']);
				$this->credits[$position]['left'] = 0.0;
			}
		}

		foreach($this->creditsPending as $position) {

			$eOperation = $this->credits[$position]['eOperation'];

			if(self::isCollective($eOperation) === FALSE) {
				$ids = iterator_to_array($this->getOpenReceivables(self::getCustomerKeys($eOperation), self::DATE_LAST), FALSE);
				$this->settleByReceivables($position, array_filter($ids, fn(int $id) => ($this->receivables[$id]['lines'][self::TO_CHECK] ?? 0.0) === $this->receivables[$id]['left']));
			}

		}

		$this->creditsPending = [];

	}

	/**
	 * Un achat et un crédit à vérifier éteignent ce que leur client doit encore à la fin de l'année, avant qu'un règlement de
	 * l'année d'après le prenne : deux dettes se compensent dès qu'elles existent toutes les deux. L'achat vaut encaissement,
	 * pour ce que la banque n'en paie à aucune date (`payPurchases()`). Le crédit à vérifier ne compte pas.
	 */
	private function compensate(string $endDate): void {

		foreach($this->creditsPending as $position) {

			$type = $this->credits[$position]['type'];

			if(in_array($type, [self::CREDIT_PURCHASE, self::CREDIT_OTHER], TRUE) === FALSE) {
				continue;
			}

			$this->credits[$position]['type'] = ($type === self::CREDIT_PURCHASE) ? self::CREDIT_COMPENSATION : $type;

			$this->settleByPiece($position, $endDate);
			$this->settleByReceivables($position, $this->getOpenReceivables($this->getPaidKeys($this->credits[$position]), $endDate));

			$this->credits[$position]['type'] = $type;

		}

	}

	/**
	 * Sur un compte collectif, un achat et un crédit à vérifier éteignent sans compter ce que l'année laisse dû : rien n'y dit
	 * que le client et le fournisseur soient la même personne. Ailleurs, ils passent après les règlements (`compensate()`).
	 */
	private function isSettledByYear(array $credit): bool {
		return ($credit['isHeld'] === FALSE and (in_array($credit['type'], [self::CREDIT_PURCHASE, self::CREDIT_OTHER], TRUE) === FALSE or self::isCollective($credit['eOperation'])));
	}

	/**
	 * Les années civiles, coupées au premier jour d'un livre des recettes et à celui qui le suit : le livre ne tient pas de
	 * compte de client, et le règlement d'une créance d'avant y entre directement en recette.
	 */
	private function getPeriods(): array {

		$startDates = [];
		$startDateFirst = $this->cFinancialYear->first()['startDate'];

		foreach($this->cFinancialYear as $eFinancialYear) {

			$startDates[$eFinancialYear['startDate']] = (
				$eFinancialYear['startDate'] !== $startDateFirst and
				($eFinancialYear->isCashReceipts() or $this->isFollowing($eFinancialYear) === FALSE)
			);

			for($year = (int)substr($eFinancialYear['startDate'], 0, 4) + 1; $year <= (int)substr($eFinancialYear['endDate'], 0, 4); $year++) {
				$startDates[IncomeBookLib::getStartDate($year)] = FALSE;
			}

		}

		// Un exercice qui s'ouvre en cours d'année n'en coupe pas le taux moyen
		$startDates = array_filter($startDates, fn(bool $isReset, string $startDate) => ($isReset or str_ends_with($startDate, '-01-01') or $startDate === $startDateFirst), ARRAY_FILTER_USE_BOTH);

		ksort($startDates);

		$periods = [];

		foreach($startDates as $startDate => $isReset) {

			if($periods !== []) {
				$periods[array_key_last($periods)]['endDate'] = date('Y-m-d', strtotime($startDate.' - 1 day'));
			}

			$periods[] = ['startDate' => $startDate, 'endDate' => self::DATE_LAST, 'isReset' => $isReset];

		}

		return $periods;

	}

	private function forgetBefore(string $date): void {

		$this->releasePending();
		$this->startDate = $date;

		foreach($this->receivables as $id => $receivable) {
			if($receivable['left'] > 0.0 and $receivable['date'] < $date) {
				$this->clear($id, $date);
			}
		}

	}

	private function clear(int $id, string $date): void {

		['left' => $left, 'lines' => $lines] = $this->receivables[$id];

		$this->move($id, -$left, array_map(fn(float $line) => -$line, $lines), $date);

	}

	/**
	 * Le seul endroit qui dit comment se règle un compte collectif, sans lettre, pièce ni tiers. Aucun texte lu ne le donne :
	 * tout ce qui y est dû dans l'année, le reste de l'année d'avant compris, forme une seule créance, dont chaque règlement
	 * prend sa part. Son hors taxes suit donc le taux moyen des ventes de ce compte, et ce qui reste au 31 décembre ouvre
	 * l'année suivante au même taux : le total des années redonne les ventes au centime.
	 *
	 * Un compte a deux masses dès qu'un règlement que rien ne nomme y cherche sa vente. Le payeur nommé prend dans la première, faite
	 * des ventes sans nom, qui garde ce qu'il paiera plus tard. Le règlement sans nom prend dans la seconde, faite de tout ce que les
	 * règlements nommés laissent à payer, ventes nommées comprises (`readFree()`).
	 *
	 * @param string|null $date Le jour où en est la lecture de l'année, ou NULL à sa fin : ce qu'un client devra de nouveau, une fois
	 *   remboursé, n'est pas encore dû
	 */
	private function gatherCollective(string $startDate, string $endDate, ?string $date): void {

		foreach($this->collective as $key => $idsByThirdParty) {

			$shares = [];

			foreach($this->getOpenReceivables([$key], $endDate) as $id) {
				$shares[$id] = $this->receivables[$id]['left'];
			}

			$poolId = $this->gather($key, $shares);

			if(isset($this->unnamedDates[$this->startDate][$key]) === FALSE or $this->unnamedDates[$this->startDate][$key] > $endDate) {
				continue;
			}

			$freeKey = self::getFreeKey($key);
			$shares = [];
			$dates = [];

			foreach($this->getOpenReceivables([$freeKey], $endDate) as $id) {
				$shares[$id] = $this->receivables[$id]['left'];
			}

			foreach($this->free[$this->startDate][$key] ?? [] as $thirdPartyId => $free) {

				$left = self::getFree($free, $endDate);

				if($left <= 0.0) {
					continue;
				}

				// Les règlements nommés prennent les plus anciennes
				$ids = ($thirdPartyId === 0) ? array_filter([$poolId], fn(?int $id) => $id !== NULL) : array_reverse($idsByThirdParty[$thirdPartyId] ?? []);

				if($date !== NULL and array_any($free['refunds'], fn(string $dateRefund) => ($date <= $dateRefund and $dateRefund <= $endDate))) {
					$owed = array_sum(array_map(fn(int $id) => ($this->receivables[$id]['date'] <= $endDate) ? $this->receivables[$id]['left'] : 0.0, $ids));
					$coming = array_sum(array_column(array_filter($free['credits'], fn(array $credit) => ($date <= $credit['date'] and $credit['date'] <= $endDate)), 'amount'));
					$left = min($left, max(round($owed - $coming, 2), 0.0));
				}

				foreach($ids as $id) {

					if($left <= 0.0) {
						break;
					}

					$share = min($left, $this->receivables[$id]['left']);

					if($share <= 0.0 or $this->receivables[$id]['date'] > $endDate) {
						continue;
					}

					$shares[$id] = $share;
					$left = round($left - $share, 2);

					// Ce que la première masse garde de l'an dernier attend un payeur : une avance sans nom ne paie que les ventes de cette année
					if($thirdPartyId === 0 and $free['gathered'] > 0.0) {
						$dates[$id] = max($startDate, $this->receivables[$id]['date']);
					}

					$this->free[$this->startDate][$key][$thirdPartyId]['gathered'] = round($this->free[$this->startDate][$key][$thirdPartyId]['gathered'] + $share, 2);

				}

			}

			$this->gather($freeKey, $shares, $dates);

		}

	}

	/** Ce qu'un client laisse encore à payer à cette date aux règlements que rien ne nomme, sans ce que leur masse en a déjà. */
	private static function getFree(array $free, string $date): float {

		$lowest = 0.0;

		foreach($free['lowest'] as $dateLowest => $amount) {

			if($dateLowest > $date) {
				break;
			}

			$lowest = $amount;

		}

		return max(round($lowest - $free['gathered'], 2), 0.0);

	}

	/**
	 * Réunit sous une clé ces parts de créances. Une créance dont la vente n'est pas connue y prend le taux des autres. Une part à
	 * vérifier est payée au même rapport que les ventes, et n'entre pas dans leur taux.
	 *
	 * @param array<int, float> $shares Ce que la masse prend de chaque créance, TVA comprise
	 * @param array<int, string> $dates La date à laquelle elle le prend, quand ce n'est pas celle de la créance
	 */
	private function gather(string $key, array $shares, array $dates = []): ?int {

		if($shares === []) {
			return NULL;
		}

		$ids = array_keys($shares);

		// La masse de l'année d'avant, sans rien de neuf
		if(count($ids) === 1 and $this->receivables[$ids[0]]['keys'] === [$key] and $this->receivables[$ids[0]]['customer'] === NULL) {
			return $ids[0];
		}

		$unknownIds = array_filter($ids, fn(int $id) => self::isUnknown($this->receivables[$id]));
		$knownIds = array_diff($ids, $unknownIds);

		$poolId = $this->createReceivable($this->receivables[$ids[0]]['eOperation'], keys: [$key]);
		$this->receivables[$poolId]['thirdPartyId'] = NULL;

		$dates += array_map(fn(int $id) => $this->receivables[$id]['date'], array_combine($ids, $ids));
		$this->receivables[$poolId]['date'] = min(array_intersect_key($dates, $shares));

		$isEstimated = array_any($knownIds, fn(int $id) => $this->receivables[$id]['rate'] !== self::RATE_EXACT);
		$compositions = [];

		foreach($knownIds as $id) {

			$receivable = $this->receivables[$id];
			$lines = self::take($receivable, $shares[$id]);
			$carried = self::takeCarried($receivable, $lines);
			$date = $dates[$id];

			$this->move($poolId, $shares[$id], $lines, $date, $carried);

			foreach($lines as $key => $line) {
				if($line !== ($carried[$key] ?? 0.0)) {
					$this->addSaleYears($poolId, $key, self::getSaleYears($receivable, $key));
				}
			}

			$this->move($id, -$shares[$id], self::getOpposite($lines), $date, self::getOpposite($carried));
			$this->receivables[$id]['gathered'][] = ['id' => $poolId, 'ht' => array_sum($lines)];

			$toCheck = $lines[self::TO_CHECK] ?? 0.0;
			$compositions[] = [round($shares[$id] - $toCheck, 2), round(array_sum($lines) - $toCheck, 2)];

		}

		$linesKnown = array_diff_key($this->receivables[$poolId]['lines'], [self::TO_CHECK => TRUE]);
		$known = round($this->receivables[$poolId]['left'] - ($this->receivables[$poolId]['lines'][self::TO_CHECK] ?? 0.0), 2);
		$share = ($known > 0.0) ? array_sum($linesKnown) / $known : 1.0;

		foreach($unknownIds as $id) {

			$receivable = $this->receivables[$id];
			$left = $shares[$id];
			$date = $dates[$id];
			$taken = self::take($receivable, $left);
			$carried = self::takeCarried($receivable, $taken);
			$opened = array_sum($carried);
			$lines = [self::UNKNOWN_VAT => $left];
			$carriedInPool = [self::UNKNOWN_VAT => $opened];

			if($known > 0.0) {

				$carriedInPool = [];
				$lines = array_map(fn(float $line) => round($line * ($left - $opened) / $known, 2), $linesKnown);

				// Une créance reprise prend le taux des autres ventes, jamais leur compte : rien ne dit ce qui a été vendu
				if($opened > 0.0) {
					$carriedInPool = [self::UNKNOWN_SALE => round($opened * $share, 2)];
					$lines[self::UNKNOWN_SALE] = round(($lines[self::UNKNOWN_SALE] ?? 0.0) + $carriedInPool[self::UNKNOWN_SALE], 2);
				}

			}

			$this->move($poolId, $left, $lines, $date, $carriedInPool);

			// Une vente sans hors taxes connu est peut-être de chacun des comptes dont elle prend le taux
			if($left !== $opened) {
				foreach($lines as $key => $line) {
					$this->addSaleYears($poolId, $key, self::getSaleYears($receivable, self::UNKNOWN_VAT));
				}
			}

			$this->move($id, -$left, [self::UNKNOWN_VAT => -$left], $date, self::getOpposite($carried));
			$this->receivables[$id]['gathered'][] = ['id' => $poolId, 'ht' => $left];

		}

		// Le taux moyen n'estime rien quand tout ce qui est dû est au même taux, au centime près que chaque vente arrondit
		$isSame = array_all($compositions, fn(array $composition) => abs($composition[1] - $composition[0] * $share) <= 0.02 + 0.0005 * $composition[0]);

		if($isEstimated or $isSame === FALSE or ($unknownIds !== [] and $known > 0.0 and round(array_sum($linesKnown) - $known, 2) !== 0.0)) {
			$this->receivables[$poolId]['rate'] = self::RATE_ESTIMATED;
		}

		return $poolId;

	}

	private function addSaleYears(int $poolId, string $key, array $years): void {
		$this->receivables[$poolId]['years'][$key] = array_unique([...$this->receivables[$poolId]['years'][$key] ?? [], ...$years]);
	}

	/** Les années des ventes que porte une ligne : une créance n'en a qu'une, celle de sa date. */
	private static function getSaleYears(array $receivable, string $key): array {
		return $receivable['years'][$key] ?? [(int)substr($receivable['date'], 0, 4)];
	}

	/** Une créance dont la vente n'est pas connue attend : sa lettre ne dirait pas le hors taxes du règlement. */
	private function settleByPiece(int $position, string $endDate = self::DATE_LAST): void {

		$credit = $this->credits[$position];
		$eOperation = $credit['eOperation'];

		// La banque paiera peut-être l'achat, même quand il a la lettre d'une vente (`compensate()`)
		if(in_array($credit['type'], [self::CREDIT_REFUND, self::CREDIT_PURCHASE, self::CREDIT_SUPPLIER], TRUE)) {
			return;
		}

		$lettering = self::getLetteringKey($eOperation);

		if($lettering !== NULL) {
			$this->settleByReceivables($position, array_filter($this->receivablesByLettering[$lettering] ?? [], $this->isKnown(...)), isLettered: TRUE);
		}

		$this->settleByReceivables($position, $this->getDocumentReceivables(self::getDocumentKeys($eOperation), $credit, $endDate), isDocument: TRUE);

	}

	/** Une créance dont le hors taxes vient de sa vente, que sa lettre, sa pièce ou son tiers peuvent donc désigner. */
	private function isKnown(int $id): bool {
		return ($this->receivables[$id]['rate'] === self::RATE_EXACT and self::isUnknown($this->receivables[$id]) === FALSE);
	}

	/**
	 * Un numéro de pièce peut revenir d'une année à l'autre, et chez un autre client : la vente due avant le règlement passe la
	 * première, celle de son montant puis la plus proche. Aucune vente à venir quand une créance de ce numéro attend déjà.
	 */
	private function getDocumentReceivables(array $documents, array $credit, string $endDate): array {

		$endDate = min($endDate, $this->getNextEndDate($credit['eOperation']['financialYear']));

		$ids = array_unique(array_merge(...array_map(fn(string $document) => $this->receivablesByDocument[$document] ?? [], $documents)));

		$ids = array_filter($ids, fn(int $id) => (
			$this->receivables[$id]['left'] > 0.0 and
			$this->receivables[$id]['date'] <= $endDate and
			self::isOtherCustomer($credit['customer'], $this->receivables[$id]['customer']) === FALSE
		));

		$isWritten = fn(int $id) => $this->receivables[$id]['date'] <= $credit['date'];

		if(array_any($ids, fn(int $id) => ($this->isKnown($id) === FALSE and $isWritten($id)))) {
			$ids = array_filter($ids, $isWritten);
		}

		// Une vente porte parfois son client en plusieurs lignes, une par taux
		$owed = [];

		foreach($ids as $id) {
			$hash = self::getGroupKey($this->receivables[$id]['eOperation']);
			$owed[$hash] = round(($owed[$hash] ?? 0.0) + $this->receivables[$id]['left'], 2);
		}

		$ids = array_filter($ids, fn(int $id) => ($this->isKnown($id) and ($isWritten($id) or self::isPaidInAdvance($credit, $this->receivables[$id], $owed[self::getGroupKey($this->receivables[$id]['eOperation'])]))));

		$getRank = fn(int $id) => [
			$isWritten($id) === FALSE,
			$this->receivables[$id]['left'] !== $credit['left'],
			abs(strtotime($credit['date']) - strtotime($this->receivables[$id]['date'])),
		];

		usort($ids, fn(int $id1, int $id2) => $getRank($id1) <=> $getRank($id2));

		return $ids;

	}

	/**
	 * Le règlement a-t-il payé cette vente avant qu'elle soit écrite ? Une avance est une partie du prix : chez le même client,
	 * il ne le dépasse pas. Sans tiers nommé des deux côtés, seul le montant de la vente le dit. Ce qui n'est pas une vente ne
	 * se paie pas d'avance.
	 */
	private static function isPaidInAdvance(array $credit, array $receivable, float $owed): bool {

		return (
			isset($receivable['lines'][self::TO_CHECK]) === FALSE and
			($credit['left'] === $owed or ($credit['left'] < $owed and self::isSameCustomer($credit['customer'], $receivable['customer'])))
		);

	}

	/** La fin de l'exercice ouvert le lendemain, au-delà de laquelle un numéro de pièce ne dit plus rien d'un règlement. */
	private function getNextEndDate(\financialYear\FinancialYear $eFinancialYear): string {

		if(isset($this->nextEndDates[$eFinancialYear['id']])) {
			return $this->nextEndDates[$eFinancialYear['id']];
		}

		$endDate = $this->cFinancialYear[$eFinancialYear['id']]['endDate'];

		$startDate = date('Y-m-d', strtotime($endDate.' + 1 day'));

		$cFinancialYearAfter = $this->cFinancialYear->find(fn(\financialYear\FinancialYear $eFinancialYearAfter) => $eFinancialYearAfter['startDate'] === $startDate);

		return $this->nextEndDates[$eFinancialYear['id']] = $cFinancialYearAfter->empty() ? $endDate : $cFinancialYearAfter->first()['endDate'];

	}

	/** Le client de cet avoir a-t-il payé quelque chose avant lui ? Sinon, la vente que l'avoir annule est bien une vente due. */
	private function hasPaidBefore(array $credit): bool {

		if($this->firstReceiptDates === NULL) {

			$this->firstReceiptDates = [];

			foreach($this->credits as $creditOther) {
				if($creditOther['type'] === self::CREDIT_RECEIPT) {
					foreach($creditOther['customer']['sureKeys'] as $key) {
						$this->firstReceiptDates[$key] ??= $creditOther['date'];
					}
				}
			}

		}

		return array_any($credit['customer']['sureKeys'], fn(string $key) => (isset($this->firstReceiptDates[$key]) and $this->firstReceiptDates[$key] <= $credit['date']));

	}

	private function settleCredit(int $position, string $endDate): void {

		$eOperation = $this->credits[$position]['eOperation'];
		$type = $this->credits[$position]['type'];

		if($type === self::CREDIT_REFUND) {
			$this->refund($position);
			return;
		}

		if($this->credits[$position]['isHeld']) {
			$this->creditsPending[] = $position;
			return;
		}

		$this->settleByPiece($position, $endDate);

		// Un règlement du client dirait le hors taxes de ce qu'il doit : l'achat et le crédit à vérifier passent après lui
		if(in_array($type, [self::CREDIT_PURCHASE, self::CREDIT_OTHER], TRUE)) {
			$this->settleByPaid($position);
			$this->creditsPending[] = $position;
			return;
		}

		$dateLast = self::isCollective($eOperation) ? $endDate : $this->credits[$position]['date'];

		// L'avance de l'an dernier est reprise avant celle de l'année
		if(self::isAdvance($eOperation['accountLabel'])) {
			foreach($this->creditsPending as $positionPending) {
				if(array_intersect($this->credits[$position]['customer']['keys'], $this->credits[$positionPending]['customer']['keys']) !== []) {
					$this->settleByReceivables($positionPending, $this->getOpenReceivables($this->getPaidKeys($this->credits[$positionPending]), $dateLast));
				}
			}
		}

		$ids = $this->getOpenReceivables($this->getPaidKeys($this->credits[$position]), $dateLast);

		if($this->credits[$position]['isReversal']) {

			// La facture à établir que l'ouverture contre-passe a son compte et son montant, que l'ordre des dates ne dit pas
			$ids = iterator_to_array($ids, FALSE);
			$isSame = fn(int $id) => ($this->receivables[$id]['accountLabel'] === $eOperation['accountLabel'] and $this->receivables[$id]['left'] === $eOperation['amount']);
			$ids = [...array_filter($ids, $isSame), ...array_filter($ids, fn(int $id) => $isSame($id) === FALSE)];
			$isEstimated = FALSE;

		} else {
			$idsOwed = iterator_to_array($ids, FALSE);
			['ids' => $ids, 'isEstimated' => $isEstimated] = $this->getPaidSales($this->credits[$position], $idsOwed);
		}

		// La perte a pris les plus anciennes par choix : la vente du même montant que l'une d'elles, ou qui doit encore celui de la perte, n'est pas plus sûre
		if($type === self::CREDIT_LOSS and $isEstimated) {

			$loss = $this->credits[$position]['left'];
			$left = $loss;
			$amounts = [];

			foreach($ids as $id) {

				if($left <= 0.0) {
					break;
				}

				$amounts[] = $this->receivables[$id]['amount'];
				$left = round($left - $this->receivables[$id]['left'], 2);

			}

			foreach($idsOwed as $id) {

				$receivable = $this->receivables[$id];

				if($receivable['rate'] === self::RATE_EXACT and ($receivable['left'] === $loss or in_array($receivable['amount'], $amounts, TRUE))) {
					$this->receivables[$id]['rate'] = self::RATE_ESTIMATED;
				}

			}

		}

		$this->settleByReceivables($position, $ids, isEstimated: $isEstimated);

		if($this->credits[$position]['left'] <= 0.0) {
			return;
		}

		if($type === self::CREDIT_TRANSFER) {
			$this->settleByReceivables($position, $this->getOpenReceivables($this->getPaidKeys($this->credits[$position]), $endDate));
			$this->transferUnknown($position);
		}

		if($type !== self::CREDIT_LOSS or $this->credits[$position]['isPending']) {
			$this->creditsPending[] = $position;
		} else if($this->credits[$position]['isReversal'] === FALSE) {
			$this->credits[$position]['toCheck'] = $this->credits[$position]['left'];
		}

	}

	/**
	 * Les ventes que paie le règlement d'un client connu : celle qui reste due pour son montant, la plus ancienne s'il y en a plusieurs,
	 * sinon toutes, dans l'ordre des dates. Une vente à venir ne compte pas : le client ne la doit pas encore. Ce qui reste d'une vente
	 * entamée n'est pas son montant : il peut aussi payer une partie d'une autre, et son taux est estimé.
	 *
	 * @param list<int> $ids Les ventes du client, de la plus ancienne à la plus récente
	 * @return array{ids: list<int>, isEstimated: bool}
	 */
	private function getPaidSales(array $credit, array $ids): array {

		$owed = round(array_sum(array_map(fn(int $id) => $this->receivables[$id]['left'], $ids)), 2);

		// L'avoir a déjà cherché la vente de son montant (`cancelByAmount()`)
		$idsSame = ($credit['type'] === self::CREDIT_CANCELLATION) ? [] : array_filter($ids, fn(int $id) => $this->receivables[$id]['left'] === $credit['left']);
		$idsWhole = array_filter($idsSame, fn(int $id) => $this->receivables[$id]['amount'] === $credit['left']);

		return [
			'ids' => ($idsSame === []) ? $ids : [array_first($idsWhole) ?? array_first($idsSame)],
			'isEstimated' => ($credit['left'] < $owed and $this->hasSeveralRates(($idsWhole === []) ? $ids : $idsWhole)),
		];

	}

	/** Ces ventes ont-elles un hors taxes différent pour un même montant ? La plus grosse donne le taux, que l'arrondi fausse le moins. */
	private function hasSeveralRates(array $ids): bool {

		return self::haveSeveralRates(array_map(fn(int $id) => $this->receivables[$id], $ids));

	}

	/** @param list<array{left: float, lines: array<string, float>}> $compositions Des montants et leur hors taxes par ligne */
	private static function haveSeveralRates(array $compositions): bool {

		$highest = array_reduce($compositions, fn(?array $highest, array $composition) => ($highest === NULL or $composition['left'] > $highest['left']) ? $composition : $highest);

		// Aucun client du compte ne doit plus rien
		if($highest === NULL) {
			return FALSE;
		}

		$share = array_sum($highest['lines']) / $highest['left'];

		return array_any($compositions, fn(array $composition) => round(abs(array_sum($composition['lines']) - $composition['left'] * $share), 2) > self::ROUNDING_GAP);

	}

	/**
	 * Le client rend ce que la banque avait payé sur son compte, ou l'achat qu'elle payait s'écrit après : rien n'en compte. Sur
	 * un compte collectif où rien ne le nomme, elle a pu payer quelqu'un d'autre, et son règlement compte.
	 */
	private function settleByPaid(int $position): void {

		foreach($this->credits[$position]['customer']['sureKeys'] as $key) {
			$this->settleByReceivables($position, array_filter($this->paidReceivables[$key] ?? [], fn(int $id) => $this->receivables[$id]['date'] <= $this->credits[$position]['date']));
		}

	}

	/** Ce qui passe d'un compte à l'autre sans que sa vente se trouve : hors taxes quand sa pièce porte la TVA à côté. */
	private function transferUnknown(int $position): void {

		$credit = $this->credits[$position];

		if($credit['left'] <= 0.0) {
			return;
		}

		$this->move($credit['receivableId'], $credit['left'], [($credit['netShare'] === NULL) ? self::UNKNOWN_VAT : self::UNKNOWN_SALE => $credit['left']], $credit['date']);

		// Une vente à venir du même compte se solde contre lui sans rien compter
		$this->credits[$position]['type'] = self::CREDIT_LOSS;
		$this->credits[$position]['isPending'] = TRUE;

	}

	/**
	 * @param bool $isDocument Le numéro de pièce est-il seul à désigner ces créances ?
	 * @param bool $isLettered Leur lettre les désigne-t-elle ?
	 * @param bool $isEstimated Le client en doit-il d'autres, à un autre taux ?
	 */
	private function settleByReceivables(int $position, iterable $ids, bool $isDocument = FALSE, bool $isLettered = FALSE, bool $isEstimated = FALSE): void {

		if($this->credits[$position]['left'] <= 0.0) {
			return;
		}

		foreach($ids as $id) {

			$credit = $this->credits[$position];
			$receivable = $this->receivables[$id];

			if($receivable['left'] <= 0.0 or $id === $credit['receivableId']) {
				continue;
			}

			$amount = min($credit['left'], $receivable['left']);
			$date = max($credit['date'], $receivable['date']);
			$rate = (($isEstimated and $receivable['rate'] === self::RATE_EXACT) or ($isDocument and self::isGuessed($credit, $receivable))) ? self::RATE_ESTIMATED : $receivable['rate'];
			$isUnknown = self::isUnknown($receivable);
			$carried = NULL;

			// Ce qu'un règlement a de trop pour ses ventes ne dit pas le taux de celle qu'il paie ensuite
			if($credit['type'] === self::CREDIT_RECEIPT and $rate === self::RATE_EXACT and $isUnknown === FALSE and $receivable['date'] > $credit['date'] and $credit['left'] < $credit['amount']) {

				$paid = array_find($this->receipts, fn(array $receipt) => ($receipt['position'] === $position and $receipt['left'] > 0.0));

				if($paid !== NULL and self::haveSeveralRates([$paid, $receivable])) {
					$rate = self::RATE_ESTIMATED;
				}

			}

			// La vente de son montant qu'un avoir sans pièce a annulée était peut-être celle qu'il paie
			if(
				$credit['type'] === self::CREDIT_RECEIPT and $rate === self::RATE_EXACT and $isUnknown === FALSE and $isDocument === FALSE and $isLettered === FALSE and
				array_any($this->cancelledSales[(string)$credit['amount']] ?? [], fn(array $cancelled) => ($cancelled['date'] <= $credit['date'] and self::isSameCustomer($cancelled['customer'], $credit['customer']) and self::haveSeveralRates([$cancelled, $receivable])))
			) {
				$rate = self::RATE_ESTIMATED;
			}

			// Un avoir retire ses propres lignes, que sa vente peut porter à un autre compte ou à un autre taux
			if($credit['type'] === self::CREDIT_CANCELLATION) {
				$lines = self::take($this->credits[$position]['reversal'], $amount, $isUnknown ? NULL : self::getCancelledShare($credit, $receivable));
			} else {
				$lines = self::take($receivable, $amount);
				$carried = self::takeCarried($receivable, $lines);
			}

			// Ce débit n'est pas une vente à défaire : il rend peut-être l'avoir, et son écriture ne le dit pas
			if($credit['type'] === self::CREDIT_CANCELLATION and ($receivable['lines'][self::TO_CHECK] ?? 0.0) === $receivable['left']) {
				$lines = [self::TO_CHECK => $amount];
				$this->addToCheck($receivable['eOperation'], -$amount);
				$this->credits[$position]['toCheck'] = max(round($credit['toCheck'] - $amount, 2), 0.0);
			}

			$this->move($id, -$amount, self::getOpposite($lines), $date, ($carried === NULL) ? NULL : self::getOpposite($carried));

			if($credit['type'] === self::CREDIT_CANCELLATION) {

				$this->receivables[$id]['isCancelled'] = TRUE;

				// Sans règlement avant lui, l'avoir est bien celui d'une vente due
				if($isDocument === FALSE and $isLettered === FALSE and $isUnknown === FALSE and $this->hasPaidBefore($credit)) {
					$this->cancelledSales[(string)$receivable['amount']][] = ['date' => $receivable['date'], 'left' => $amount, 'lines' => self::take($receivable, $amount), 'customer' => $receivable['customer']];
				}

				$sold = $this->sold[$id] ?? ['amount' => $receivable['left'], 'lines' => $receivable['lines']];

				// Le même hors taxes est la même vente, dont un intermédiaire a gardé une part
				if($isUnknown === FALSE and isset($lines[self::TO_CHECK]) === FALSE and $sold['amount'] > 0.0 and abs(array_sum($credit['reversal']['lines']) - array_sum($sold['lines'])) > self::ROUNDING_GAP and self::haveSeveralRates([$credit['reversal'], ['left' => $sold['amount'], 'lines' => $sold['lines']]])) {
					$this->misplace($position, $amount);
				}

			}

			// Un acompte passé en perte n'a pas été payé : la banque ne peut pas le rendre
			if($credit['type'] === self::CREDIT_LOSS) {
				$this->receivables[$id]['isDoubtful'] = TRUE;
			}

			// L'avoir et la perte ne comptent rien eux-mêmes : c'est le règlement de ce qu'ils laissent dû qui est estimé
			if($isEstimated and $receivable['rate'] === self::RATE_EXACT and in_array($credit['type'], [self::CREDIT_CANCELLATION, self::CREDIT_LOSS], TRUE)) {
				$this->receivables[$id]['rate'] = self::RATE_ESTIMATED;
			}

			if($credit['type'] === self::CREDIT_CANCELLATION and $this->receivables[$id]['left'] === 0.0) {
				$this->closeCancelled($id, $position, $amount, $date, $isUnknown);
			}

			$this->useCredit($position, $amount, $date);

			if($isDocument === FALSE and $isLettered === FALSE and $amount !== $credit['amount']) {
				$this->receivables[$id]['isShared'] = TRUE;
			}

			if(in_array($credit['type'], [self::CREDIT_RECEIPT, self::CREDIT_COMPENSATION], TRUE)) {

				// La vente d'avant le premier exercice n'est pas écrite, mais son règlement peut porter sa TVA
				if($isUnknown and $credit['netShare'] !== NULL) {
					$lines = [self::UNKNOWN_SALE => round($amount * $credit['netShare'], 2)];
					$carried = [self::UNKNOWN_SALE => round(array_sum($carried) * $credit['netShare'], 2)];
				}

				// Deux dettes ne se compensent que le jour où elles existent toutes les deux
				$eOperation = ($credit['type'] === self::CREDIT_COMPENSATION and $receivable['date'] > $credit['date']) ? $receivable['eOperation'] : $credit['eOperation'];

				$this->addLines($eOperation, $lines, $rate, carried: $carried);

				if($credit['isUnproven']) {
					$this->addUnproven($eOperation, $lines, $carried);
				}

				if($credit['type'] === self::CREDIT_COMPENSATION) {
					$this->credits[$position]['toCheck'] = round($credit['toCheck'] - $amount, 2);
				}

				// Ce qui est à vérifier n'a pas compté : un remboursement ne le retire pas
				$this->receipts[] = [
					'date' => $eOperation['date'],
					'position' => $position,
					'accountKey' => self::getMixedKey($credit['eOperation']),
					// Un règlement que rien ne nomme est celui du client de sa vente
					'customer' => ($credit['customer']['thirdParty'] === NULL) ? $receivable['customer'] ?? $credit['customer'] : $credit['customer'],
					'left' => round($amount - ($lines[self::TO_CHECK] ?? 0.0), 2),
					'lines' => array_diff_key($lines, [self::TO_CHECK => TRUE]),
					'rate' => $rate,
					'carried' => $carried,
				];

			} else if($credit['type'] === self::CREDIT_TRANSFER) {

				$this->move($credit['receivableId'], $amount, $lines, $credit['date'], $carried);

				if($rate !== self::RATE_EXACT) {
					$this->receivables[$credit['receivableId']]['rate'] = $rate;
				}

			}

			$eOperationLast = ($receivable['date'] > $credit['date']) ? $receivable['eOperation'] : $credit['eOperation'];

			// Sur un compte collectif, l'achat est peut-être celui d'un autre : la vente qu'il éteint ne compte pas (`isSettledByYear()`)
			if($credit['type'] === self::CREDIT_PURCHASE) {
				$this->addUnproven($eOperationLast, $lines, $carried);
			}

			if(in_array($credit['type'], [self::CREDIT_COMPENSATION, self::CREDIT_OTHER, self::CREDIT_PURCHASE], TRUE) or $credit['extinguishedRank'] !== NULL) {
				$extinguishedRank = $credit['extinguishedRank'] ?? (($credit['type'] === self::CREDIT_COMPENSATION) ? self::EXTINGUISHED_SETTLED : self::EXTINGUISHED_UNPROVEN);
				$this->extinguished[] = ['type' => $credit['type'], 'rank' => $extinguishedRank, 'position' => $position, 'eOperation' => $eOperationLast, 'date' => $date, 'customer' => $credit['customer'], 'left' => $amount, 'lines' => $lines, 'rate' => $rate, 'carried' => $carried];
			}

			// Avant de demander la suivante, qui se cherche parmi celles qui sont soldées
			if($this->credits[$position]['left'] <= 0.0) {
				return;
			}

		}

	}

	/** Un avoir retiré d'une vente d'un autre taux que la sienne est à vérifier, même si la banque rend ensuite ce qu'il en reste. */
	private function misplace(int $position, float $amount): void {

		$misplaced = min(round($this->credits[$position]['misplaced'] + $amount, 2), $this->credits[$position]['amount']);

		$this->credits[$position]['misplaced'] = $misplaced;
		$this->credits[$position]['toCheck'] = max($this->credits[$position]['toCheck'], $misplaced);

	}

	/**
	 * Une vente éteinte par un avoir d'un autre taux garde un hors taxes que plus personne ne paiera : il n'est pas dû, et l'avoir est à
	 * vérifier pour ce qu'il en a éteint. Rien à vérifier quand la vente elle-même n'est pas dans les écritures.
	 */
	private function closeCancelled(int $id, int $position, float $amount, string $date, bool $isUnknown): void {

		$lines = array_filter($this->receivables[$id]['lines'], fn(float $line) => $line !== 0.0);

		if($lines === []) {
			return;
		}

		$this->move($id, 0.0, array_map(fn(float $line) => -$line, $lines), $date);

		// Les centimes d'arrondi de plusieurs lignes ne disent pas un autre taux
		if($isUnknown === FALSE and abs(round(array_sum($lines), 2)) > 0.05) {
			$this->misplace($position, $amount);
		}

	}

	/**
	 * L'avoir qui éteint une vente en défait tout le hors taxes, même plus grand que ce que le client en devait : l'intermédiaire
	 * garde parfois sa commission, et ce qui lui reste alors dû est une dépense.
	 */
	private static function getCancelledShare(array $credit, array $receivable): ?float {

		$cancelled = array_sum($credit['reversal']['lines']);

		if($credit['left'] <= $receivable['left'] or $cancelled <= 0.0) {
			return NULL;
		}

		return min(array_sum($receivable['lines']) / $cancelled, 1.0);

	}

	/**
	 * Un numéro de pièce peut désigner la vente d'un autre client du même compte collectif. Le montant de cette vente ou un
	 * tiers nommé des deux côtés le confirme ; sinon son taux est une estimation, sauf sans TVA.
	 */
	private static function isGuessed(array $credit, array $receivable): bool {

		return (
			$credit['left'] !== $receivable['left'] and
			self::isSameCustomer($credit['customer'], $receivable['customer']) === FALSE and
			round(array_sum($receivable['lines']) - $receivable['left'], 2) !== 0.0
		);

	}

	/**
	 * Un remboursement ou un chèque revenu impayé se retire l'année où il a lieu, s'il rend quelque chose de connu sur ce compte :
	 * les avoirs qui attendent encore, même pour une partie, le règlement de son montant, une avance ou un crédit d'à-nouveaux, à défaut
	 * le dernier règlement du client, dont la vente redevient due. Le taux est estimé quand il y en a plusieurs possibles. Sans aucun nom, tout
	 * client du compte peut avoir été remboursé. Le reste est à vérifier, et l'achat que la banque a payé (`payPurchases()`).
	 *
	 * Sur un compte collectif sans tiers, l'exploitant ou l'associé ne rend qu'un avoir : son écriture peut aussi corriger un
	 * règlement mal enregistré, et le retirer à tort avertirait trop tard du seuil.
	 */
	private function refund(int $position): void {

		$eOperation = $this->credits[$position]['eOperation'];
		$purchased = $this->credits[$position]['purchased'];
		$left = round($this->credits[$position]['left'] - $purchased, 2);
		$isUnproven = ($this->credits[$position]['isOwner'] and $this->credits[$position]['customer']['sureKeys'] === []);

		$this->credits[$position]['left'] = 0.0;

		$positionsPending = $this->getPendingPositions($eOperation, $isUnproven ? [self::CREDIT_CANCELLATION] : [self::CREDIT_RECEIPT, self::CREDIT_CANCELLATION, self::CREDIT_TRANSFER, self::CREDIT_LOSS]);

		// L'acompte ou l'avoir de son montant est celui qu'elle rend, payé ou non : elle n'en rend pas un autre à sa place
		$positionsSame = array_filter($positionsPending, fn(int $positionPending) => $this->credits[$positionPending]['left'] === $left);

		$indexes = self::getRefundableIndexes($eOperation, $isUnproven ? [] : $this->receipts);

		// Un autre avoir, ou un règlement, a ce montant à un autre taux : rien ne dit lequel elle rend
		$isEstimated = ($this->credits[$position]['isGuessed'] or $this->isRefundEstimated($left, $positionsSame, $this->getSameReceiptIndexes($indexes, $left)));

		if($positionsSame === []) {

			// N'importe quel client du compte peut avoir été remboursé
			if($isUnproven === FALSE and self::isUnnamed($this->credits[$position])) {
				$indexes = array_values(array_unique([...$indexes, ...$this->getAccountReceiptIndexes($eOperation)]));
			}

			$indexesSame = $this->getSameReceiptIndexes($indexes, $left);

			// Les avoirs qui attendent encore passent avant ce règlement s'ils suffisent, sauf celui qu'un autre remboursement rend en entier
			$cancelled = array_sum(array_map(fn(int $positionPending) => ($this->credits[$positionPending]['type'] === self::CREDIT_CANCELLATION and $this->credits[$positionPending]['isPaired'] === FALSE) ? $this->credits[$positionPending]['left'] : 0.0, $positionsPending));

			if($indexesSame !== [] and round($cancelled, 2) < $left) {
				$positionsPending = [];
				$indexes = $indexesSame;
			}

			$isEstimated = $this->isRefundEstimated($left, $positionsPending, $indexes);

		}

		foreach(($positionsSame !== []) ? $positionsSame : $positionsPending as $positionPending) {

			$credit = $this->credits[$positionPending];
			$amount = min($left, $this->getRefundableAmount($credit, $eOperation['date']));

			if($amount <= 0.0) {
				continue;
			}

			$left = round($left - $amount, 2);
			$this->useCredit($positionPending, $amount, $eOperation['date']);

			if($credit['type'] === self::CREDIT_CANCELLATION) {
				$this->credits[$positionPending]['toCheck'] = max(round($credit['toCheck'] - $amount, 2), $credit['misplaced']);
				$this->addLines($eOperation, self::take($this->credits[$positionPending]['reversal'], $amount), $isEstimated ? self::RATE_ESTIMATED : self::RATE_EXACT, sign: -1);
				continue;
			}

			[$lines, $rate] = $this->getUnknownLines($credit, $amount);

			if($credit['type'] === self::CREDIT_RECEIPT) {
				$this->addLines($credit['eOperation'], $lines, $rate);
			}

			$this->addLines($eOperation, $lines, $rate, sign: -1);

		}

		foreach($indexes as $index) {

			$amount = min($left, $this->receipts[$index]['left']);

			if($amount <= 0.0) {
				break;
			}

			$lines = self::take($this->receipts[$index], $amount);
			$carried = self::takeCarried($this->receipts[$index], $lines);
			$rate = ($isEstimated and $this->receipts[$index]['rate'] === self::RATE_EXACT) ? self::RATE_ESTIMATED : $this->receipts[$index]['rate'];
			$left = round($left - $amount, 2);

			$this->addLines($eOperation, $lines, $rate, sign: -1, carried: $carried);
			$this->createReceivable($eOperation, $amount, $lines, $rate, carried: $carried);

		}

		if($purchased + $left > 0.0) {
			$this->addToCheck($eOperation, -round($purchased + $left, 2));
		}

		$left = round($left - $this->drawPending($eOperation, self::CREDIT_OTHER, $left), 2);

		// Ce qu'elle paie ici avait éteint une vente : le client la doit de nouveau, même d'avant un livre des recettes ou un exercice manquant
		// (`forgetBefore()`), car un remboursement rend par nature de l'argent reçu plus tôt
		foreach(self::getRefundableIndexes($eOperation, array_filter($this->extinguished, fn(array $extinguished) => $extinguished['type'] === self::CREDIT_OTHER)) as $index) {

			$amount = min($left, $this->extinguished[$index]['left']);

			if($amount <= 0.0) {
				break;
			}

			$left = round($left - $amount, 2);
			$lines = self::take($this->extinguished[$index], $amount);
			$carried = self::takeCarried($this->extinguished[$index], $lines);
			$this->createReceivable($eOperation, $amount, $lines, $this->extinguished[$index]['rate'], carried: $carried);

		}

		if($left > 0.0) {

			$id = $this->createReceivable($eOperation, $left, [self::TO_CHECK => $left], keys: []);

			foreach(self::getCustomer($eOperation)['sureKeys'] as $key) {
				$this->paidReceivables[$key][] = $id;
			}

		}

	}

	/** Les règlements de tous les clients de ce compte, avant la date du remboursement, du dernier au premier. */
	private function getAccountReceiptIndexes(Operation $eOperation): array {

		$receipts = array_filter($this->receipts, fn(array $receipt) => ($receipt['left'] > 0.0 and $receipt['date'] <= $eOperation['date'] and $receipt['accountKey'] === self::getMixedKey($eOperation)));

		uasort($receipts, fn(array $receipt1, array $receipt2) => $receipt2['date'] <=> $receipt1['date']);

		return array_keys($receipts);

	}

	/** De ces règlements, ceux de ce montant, du dernier au premier : un chèque revenu impayé est rendu en entier. */
	private function getSameReceiptIndexes(array $indexes, float $amount): array {

		$indexesByCredit = [];

		foreach($indexes as $index) {
			$indexesByCredit[$this->receipts[$index]['position']][] = $index;
		}

		return array_merge(...array_filter($indexesByCredit, fn(array $indexesSame) => round(array_sum(array_map(fn(int $index) => $this->receipts[$index]['left'], $indexesSame)), 2) === $amount));

	}

	/** Ce que ce remboursement peut rendre a-t-il plusieurs taux, sans qu'il rende tout ? */
	private function isRefundEstimated(float $amount, array $positions, array $indexes): bool {

		$compositions = [
			...array_map(fn(int $position) => $this->credits[$position]['reversal'], array_filter($positions, fn(int $position) => $this->credits[$position]['type'] === self::CREDIT_CANCELLATION)),
			...array_map(fn(int $index) => $this->receipts[$index], $indexes),
		];

		return ($amount < round(array_sum(array_column($compositions, 'left')), 2) and self::haveSeveralRates($compositions));

	}

	/**
	 * Un acompte facturé ne se rend que payé : ce que son client en doit encore n'a pas compté (`transferUnknown()`), et le reste du
	 * remboursement est à vérifier. Celui qu'un règlement d'un autre montant a soldé parce qu'il était le plus ancien n'est peut-être pas
	 * payé, tant que son client doit autre chose. Celui qu'un règlement sans nom de son montant a soldé ne l'est peut-être pas non plus,
	 * si une autre vente était due ce jour-là, ou l'est redevenue par un impayé, ni celui qu'une perte a soldé : rien ne se retire, et
	 * tout est à vérifier.
	 */
	private function getRefundableAmount(array $credit, string $date): float {

		if($credit['receivableId'] === NULL or self::isAdvance($credit['eOperation']['accountLabel']) === FALSE) {
			return $credit['left'];
		}

		if($this->receivables[$credit['receivableId']]['isDoubtful']) {
			return 0.0;
		}

		$owed = $this->getOwedLines($credit['receivableId']);

		if($this->receivables[$credit['receivableId']]['isShared']) {
			foreach($this->getOpenReceivables($this->receivables[$credit['receivableId']]['keys'], $date) as $id) {
				$owed += $this->receivables[$id]['left'];
			}
		}

		return max(round($credit['left'] - $owed, 2), 0.0);

	}

	/** Le hors taxes qu'une créance attend encore. Une masse qui doit encore ne dit pas laquelle de ses ventes est payée : celle-ci peut ne pas l'être. */
	private function getOwedLines(int $id): float {

		$owed = array_sum($this->receivables[$id]['lines']);

		foreach($this->receivables[$id]['gathered'] as ['id' => $poolId, 'ht' => $ht]) {
			$owed += min($ht, $this->getOwedLines($poolId));
		}

		return $owed;

	}

	/** Ce qui a soldé les ventes d'un client avant la date de son remboursement, du dernier au premier. */
	private static function getRefundableIndexes(Operation $eOperation, array $receipts): array {

		$receipts = array_filter($receipts, fn(array $receipt) => ($receipt['left'] > 0.0 and $receipt['date'] <= $eOperation['date']));

		uasort($receipts, fn(array $receipt1, array $receipt2) => $receipt2['date'] <=> $receipt1['date']);

		return self::getRefundable($eOperation, $receipts);

	}

	/** Les crédits en attente qu'un remboursement peut rendre, du plus ancien au plus récent. */
	private function getPendingPositions(Operation $eOperation, array $types): array {

		$pending = [];

		foreach($this->creditsPending as $position) {
			if(in_array($this->credits[$position]['type'], $types, TRUE)) {
				$pending[$position] = $this->credits[$position];
			}
		}

		return self::getRefundable($eOperation, $pending);

	}

	/**
	 * Ce qu'un remboursement peut rendre : ce qui est à son client, quelle que soit la ligne qui le nomme, ou, quand rien ne le nomme
	 * sur un compte collectif, ce que rien n'y nomme non plus.
	 *
	 * @param array<int, array> $credits chacun son `customer`, par rang
	 * @return list<int> les rangs
	 */
	private static function getRefundable(Operation $eOperation, array $credits): array {

		$customer = self::getCustomer($eOperation);
		$isNamedElsewhere = (self::isCollective($eOperation) and $customer['thirdParty'] !== NULL);

		return array_keys(array_filter($credits, fn(array $credit) => (
			self::isSameCustomer($customer, $credit['customer']) or
			($isNamedElsewhere === FALSE and array_intersect($customer['keys'], $credit['customer']['keys']) !== [])
		)));

	}

	/** Ce que la banque paie de ces crédits, qui n'ont rien compté : elle ne rend alors rien d'un règlement. */
	private function drawPending(Operation $eOperation, string $type, float $available): float {

		$left = $available;

		foreach($this->getPendingPositions($eOperation, [$type]) as $position) {
			$amount = min($left, $this->credits[$position]['left']);
			$this->useCredit($position, $amount, $eOperation['date']);
			$left = round($left - $amount, 2);
		}

		return round($available - $left, 2);

	}

	/** Le client de ce crédit a-t-il une vente écrite avant lui ? */
	private function hasSale(array $credit): bool {

		return array_any($this->receivables, fn(array $receivable) => (
			$receivable['date'] <= $credit['date'] and
			$receivable['customer'] !== NULL and
			self::isSameCustomer($credit['customer'], $receivable['customer'])
		));

	}

	/**
	 * Les règlements dont aucune vente ne se trouve comptent quand même : la somme est reçue. L'avoir au nom d'un client sans aucune
	 * vente est à vérifier : celle qu'il annule est peut-être restée due sous un autre nom, ou sans nom.
	 */
	private function releasePending(): void {

		foreach($this->creditsPending as $position) {

			$type = $this->credits[$position]['type'];

			if($type === self::CREDIT_RECEIPT) {
				$this->settleByPaid($position);
			}

			$credit = $this->credits[$position];

			if($type === self::CREDIT_CANCELLATION and $credit['left'] > 0.0 and self::isUnnamed($credit) === FALSE and $this->hasSale($credit) === FALSE) {
				$this->credits[$position]['toCheck'] = $credit['left'];
			}

			// Le client a payé la vente qu'un achat, un crédit à vérifier ou une perte avait éteinte : elle dit le hors taxes de son règlement.
			// Payée en argent, elle n'a pas été compensée, et ne compte qu'une fois
			if($credit['type'] === self::CREDIT_RECEIPT and $credit['left'] > 0.0) {

				// Ce qu'un livre des recettes ou un exercice manquant a fait oublier ne se paie plus (`forgetBefore()`)
				$indexes = self::getRefundableIndexes($credit['eOperation'], array_filter($this->extinguished, fn(array $extinguished) => $extinguished['date'] >= $this->startDate));

				$isSame = fn(int $index) => $this->extinguished[$index]['left'] === $credit['left'];

				// Son montant désigne une vente compensée, et aucune créance encore due : s'il en paie une autre, son année n'est pas sûre
				$isCompensated = (
					array_any($indexes, fn(int $index) => ($isSame($index) and $this->extinguished[$index]['type'] === self::CREDIT_COMPENSATION)) and
					array_any($indexes, fn(int $index) => ($isSame($index) and $this->extinguished[$index]['rank'] === self::EXTINGUISHED_OWED)) === FALSE
				);

				// À rang égal, celle de son montant d'abord, sauf parmi les créances encore dues, puis la plus récente
				$ranks = [];

				foreach($indexes as $index) {
					$ranks[$index] = [$this->extinguished[$index]['rank'], $this->extinguished[$index]['rank'] !== self::EXTINGUISHED_OWED and $isSame($index) === FALSE];
				}

				asort($ranks);

				foreach(array_keys($ranks) as $index) {

					$amount = min($credit['left'], $this->extinguished[$index]['left']);

					if($amount <= 0.0) {
						break;
					}

					$credit['left'] = round($credit['left'] - $amount, 2);
					$lines = self::take($this->extinguished[$index], $amount);
					$carried = self::takeCarried($this->extinguished[$index], $lines);

					if($this->extinguished[$index]['type'] === self::CREDIT_COMPENSATION) {
						$this->cancelCompensation($this->extinguished[$index], $amount, $lines, $carried, $credit['date']);
						$this->useCredit($position, $amount, $credit['date']);
					} else if($this->extinguished[$index]['type'] === self::CREDIT_OTHER and substr($this->extinguished[$index]['eOperation']['date'], 0, 4) < substr($credit['date'], 0, 4)) {
						// Payée une autre année, elle laisse le doute à celle où elle a été éteinte (`checkExtinguished()`)
						$this->addUnproven($this->extinguished[$index]['eOperation'], $lines, $carried);
					}

					$this->addLines($credit['eOperation'], $lines, $this->extinguished[$index]['rate'], carried: $carried);

					if($credit['isUnproven'] or ($isCompensated and $this->extinguished[$index]['type'] !== self::CREDIT_COMPENSATION)) {
						$this->addUnproven($credit['eOperation'], $lines, $carried);
					}

				}

			}

			if($credit['type'] === self::CREDIT_RECEIPT and $credit['left'] > 0.0) {

				[$lines, $rate] = $this->getUnknownLines($credit, $credit['left']);
				$this->addLines($credit['eOperation'], $lines, $rate);

				// Sans vente dans les écritures, tout ce qu'il compte est incertain
				if($credit['isUnproven']) {
					$this->addUnproven($credit['eOperation'], $lines, $lines);
				}

			}

			$this->credits[$position]['left'] = 0.0;

		}

		$this->creditsPending = [];

	}

	/** La vente redevient due jusqu'au jour où son client la paie, et l'achat est de nouveau à vérifier. */
	private function cancelCompensation(array $extinguished, float $amount, array $lines, array $carried, string $date): void {

		$this->addLines($extinguished['eOperation'], $lines, $extinguished['rate'], sign: -1, carried: $carried);
		$this->credits[$extinguished['position']]['toCheck'] = round($this->credits[$extinguished['position']]['toCheck'] + $amount, 2);
		$this->useCredit($extinguished['position'], -$amount, $extinguished['date']);

		$this->clear($this->createReceivable($extinguished['eOperation'], $amount, $lines, $extinguished['rate'], carried: $carried), $date);

	}

	/**
	 * Le hors taxes d'un règlement sans vente connue : la TVA de son écriture, sinon le TTC. Quand son compte ne doit plus rien, aucune
	 * vente n'en dit le taux.
	 */
	private function getUnknownLines(array $credit, float $amount): array {

		if($credit['netShare'] !== NULL) {
			return [[self::UNKNOWN_SALE => round($amount * $credit['netShare'], 2)], self::RATE_EXACT];
		}

		return [[self::UNKNOWN_VAT => $amount], self::RATE_EXACT];

	}

	private function addLines(Operation $eOperation, array $lines, string $rate, int $sign = 1, array $carried = []): void {

		foreach($lines as $key => $amount) {

			if($amount === 0.0) {
				continue;
			}

			if($key === self::TO_CHECK) {
				$this->addToCheck($eOperation, $sign * $amount);
				continue;
			}

			$account = $this->getLineAccount($eOperation, $key);

			if($account['isCollected'] === FALSE) {

				// Le 70 rangé en annexe : rien ne dit que ce règlement soit celui d'une vente agricole
				if(self::isUnknownKey($key)) {
					$this->addToCheck($eOperation, $sign * $amount);
				} else {
					$this->lines['ancillaryPaid'][] = [
						'eFinancialYear' => $eOperation['financialYear'],
						'date' => $eOperation['date'],
						'accountLabel' => $account['accountLabel'],
						'amount' => $sign * $amount,
					];
				}

				continue;

			}

			$this->lines['added'][] = [
				'eFinancialYear' => $eOperation['financialYear'],
				'date' => $eOperation['date'],
				'accountNumber' => $account['accountNumber'],
				'accountLabel' => $account['accountLabel'],
				'vatRate' => $account['vatRate'],
				'amount' => $sign * $amount,
				'rate' => ($key === self::UNKNOWN_VAT and $this->hasVat($eOperation['financialYear'])) ? self::RATE_NONE : $rate,
				'carried' => round($sign * ($carried[$key] ?? 0.0), 2),
				'eOperation' => $eOperation,
			];

		}

	}

	/** Le compte de vente d'une ligne, ou le 70 quand sa vente n'est pas dans les écritures. */
	private function getLineAccount(Operation $eOperation, string $key): array {

		return self::isUnknownKey($key) ? [
			'accountNumber' => IncomeBookLib::SALES_CLASS,
			'accountLabel' => \account\AccountLabelLib::pad(IncomeBookLib::SALES_CLASS),
			'vatRate' => NULL,
			'isCollected' => $this->isCollected($eOperation['financialYear'], IncomeBookLib::SALES_CLASS),
		] : $this->accounts[$key];

	}

	private static function isUnknownKey(string $key): bool {
		return in_array($key, [self::UNKNOWN_SALE, self::UNKNOWN_VAT], TRUE);
	}

	private function hasVat(\financialYear\FinancialYear $eFinancialYear): bool {

		return $this->hasVat[$eFinancialYear['id']] ??= \financialYear\FinancialYearLib::getHasVatByFinancialYear(\structure\Structure::getConnected(), $this->cFinancialYear[$eFinancialYear['id']]);

	}

	private function addReplaced(array $operations): void {

		foreach($operations as $eOperation) {

			if($this->isCollected($eOperation['financialYear'], $eOperation['accountNumber']) === FALSE) {
				$this->lines['ancillaryIds'][] = $eOperation['id'];
				continue;
			}

			$this->lines['replaced'][] = [
				'id' => $eOperation['id'],
				'eFinancialYear' => $eOperation['financialYear'],
				'date' => $eOperation['date'],
				'accountNumber' => $eOperation['accountNumber'],
				'accountLabel' => $eOperation['accountLabel'],
				'amount' => -$eOperation->getSignedAmount(),
			];

		}

	}

	/**
	 * Le seul endroit qui range une somme hors du total, faute de savoir si elle a été reçue, ou rendue si elle est négative.
	 * Le montant est celui du compte de client, TVA comprise.
	 */
	private function addToCheck(Operation $eOperation, float $amount): void {

		$this->lines[($amount > 0.0) ? 'toCheck' : 'toCheckPaid'][] = [
			'eFinancialYear' => $eOperation['financialYear'],
			'date' => $eOperation['date'],
			'amount' => abs($amount),
			'eOperation' => $eOperation,
		];

	}

	/**
	 * Une vente dont rien ne dit si elle est payée, ligne par ligne, qu'elle compte (`isUnproven`) ou non. Sans vente dans les écritures, une ligne n'y est
	 * que pour `$carried`, ce qu'elle doit à une créance reprise ou ce qu'un règlement compte sans vente connue : le reste est une dépense
	 * refacturée, que la classe 7 n'a jamais comptée. Une vente annexe compte déjà à sa date.
	 */
	private function addUnproven(Operation $eOperation, array $lines, array $carried = []): void {

		foreach(array_diff_key($lines, [self::TO_CHECK => TRUE]) as $key => $line) {

			$amount = self::isUnknownKey($key) ? ($carried[$key] ?? 0.0) : $line;
			$account = $this->getLineAccount($eOperation, $key);

			if($amount === 0.0 or $account['isCollected'] === FALSE) {
				continue;
			}

			$this->lines['unproven'][] = [
				'eFinancialYear' => $eOperation['financialYear'],
				'date' => $eOperation['date'],
				'accountLabel' => $account['accountLabel'],
				'amount' => $amount,
				'eOperation' => $eOperation,
			];

		}

	}

	/** Un achat au crédit d'un client, sans ce qui a compensé une vente, et l'avoir ou la perte qui n'a pas trouvé la sienne (`cancelByAmount()`). */
	private function checkCredits(): void {

		// Rien n'a été encaissé au taux de cet avoir, et la vente qu'il annulerait est encore due : la banque a pu rendre autre chose
		foreach($this->paired as $position => $credit) {

			$accountKey = self::getMixedKey($credit['eOperation']);
			$sold = ['amount' => $credit['left'], 'lines' => $this->getAccountLines($credit['reversal']['lines'])];

			$isCollected = array_any($this->receipts, fn(array $receipt) => (
				$receipt['left'] > 0.0 and
				$receipt['date'] <= $credit['date'] and
				$receipt['accountKey'] === $accountKey and
				self::haveSeveralRates([$credit['reversal'], $receipt]) === FALSE
			));

			$isOwed = array_any(array_keys($this->sold, $sold, TRUE), fn(int $id) => (
				$this->getOwedLines($id) > 0.0 and
				$this->receivables[$id]['date'] <= $credit['date'] and
				self::getMixedKey($this->receivables[$id]['eOperation']) === $accountKey
			));

			if($isCollected === FALSE and $isOwed) {
				$this->credits[$position]['toCheck'] = $credit['left'];
			}

		}

		foreach($this->credits as $credit) {
			if($credit['toCheck'] > 0.0) {
				$this->addToCheck($credit['eOperation'], in_array($credit['type'], [self::CREDIT_CANCELLATION, self::CREDIT_LOSS], TRUE) ? -$credit['toCheck'] : $credit['toCheck']);
			}
		}

	}

	/** Une facture reprend une avance qu'aucune écriture n'a reçue : sans ce signal, sa part de la vente ne serait nulle part. */
	private function checkAdvances(): void {

		foreach($this->receivables as $receivable) {
			if($receivable['isAdvance'] and $receivable['left'] > 0.0 and $receivable['rate'] === self::RATE_EXACT and self::isUnknown($receivable) === FALSE and ($receivable['lines'][self::TO_CHECK] ?? 0.0) === 0.0) {
				$this->addToCheck($receivable['eOperation'], $receivable['left']);
				$this->addUnproven($receivable['eOperation'], $receivable['lines']);
			}
		}

	}

	/**
	 * Les ventes qu'un crédit à vérifier a éteintes, sans celles que la banque a rendues dues, ni celles que leur client a payées ensuite :
	 * leur paiement dit déjà ce qu'il laisse de doute (`releasePending()`).
	 */
	private function checkExtinguished(): void {

		foreach($this->extinguished as $extinguished) {
			if($extinguished['type'] === self::CREDIT_OTHER) {
				$this->addUnproven($extinguished['eOperation'], $extinguished['lines'], $extinguished['carried']);
			}
		}

	}

	/** Les ventes encore dues au 31 décembre de chaque année des exercices demandés, hors taxes, par compte. */
	private function readUnpaid(\Collection $cFinancialYear): void {

		if($this->receivables === []) {
			return;
		}

		$years = range((int)substr(min($cFinancialYear->getColumn('startDate')), 0, 4), (int)substr(max($cFinancialYear->getColumn('endDate')), 0, 4));

		foreach($years as $year) {

			$amounts = [];
			$recents = [];

			foreach($this->receivables as $id => $receivable) {

				if($receivable['isAdvance']) {
					continue;
				}

				[, $lines, $carried] = $this->getStateAt($id, IncomeBookLib::getEndDate($year));

				foreach($lines as $key => $amount) {

					$opened = $carried[$key] ?? 0.0;
					$isRecent = (array_intersect(self::getSaleYears($receivable, $key), [$year - 1, $year]) !== []);

					$amounts[$key] = ($amounts[$key] ?? 0.0) + $amount;
					$recents[$key] = ($recents[$key] ?? 0.0) + ($isRecent ? $amount - $opened : 0.0) + (isset($this->openedYears[$year]) ? $opened : 0.0);

				}

			}

			// Une vente et son extourne ont chacune la clé de leur exercice : le compte les réunit
			$unpaid = [];

			foreach($amounts as $key => $amount) {

				$isUnknown = self::isUnknownKey($key);

				if($key === self::TO_CHECK or ($isUnknown === FALSE and $this->accounts[$key]['isCollected'] === FALSE)) {
					continue;
				}

				$accountLabel = $isUnknown ? \account\AccountLabelLib::pad(IncomeBookLib::SALES_CLASS) : $this->accounts[$key]['accountLabel'];

				$unpaidKey = $accountLabel.'-'.(int)$isUnknown;

				$unpaid[$unpaidKey] ??= [
					'year' => $year,
					'accountNumber' => $isUnknown ? IncomeBookLib::SALES_CLASS : $this->accounts[$key]['accountNumber'],
					'accountLabel' => $accountLabel,
					'amount' => 0.0,
					'recent' => 0.0,
					'isUnknown' => $isUnknown,
					'intermediated' => 0.0,
				];

				$unpaid[$unpaidKey]['amount'] += $amount;
				$unpaid[$unpaidKey]['recent'] += $recents[$key];
				$unpaid[$unpaidKey]['intermediated'] += ($isUnknown === FALSE and $this->accounts[$key]['isIntermediated']) ? $amount : 0.0;

			}

			foreach($unpaid as $line) {

				$line['amount'] = round($line['amount'], 2);
				$line['recent'] = round($line['recent'], 2);
				$line['intermediated'] = max(round(min($line['intermediated'], $line['amount']), 2), 0.0);

				if($line['amount'] !== 0.0) {
					$this->lines['unpaid'][] = $line;
				}

			}

		}

	}

	/**
	 * Les aides et les produits à recevoir que la classe 7 compte l'année où ils sont constatés, alors que le micro-BA les
	 * compte à leur encaissement (`readUncounted()`) : ce montant se dit à côté du total. Par compte de tiers, ce
	 * que l'année a constaté en produit et que son solde du 31 décembre porte encore, les encaissements soldant d'abord les
	 * années d'avant. Les constatations de la clôture ne comptent pas en recettes et n'y sont pas.
	 */
	private function readGrants(\Collection $cOperationThirdParty, array $groups): void {

		$balances = [];
		$grants = [];

		foreach($cOperationThirdParty as $eOperation) {

			if(
				\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], self::GRANT_CLASSES) === FALSE or
				($eOperation['isOpening'] and $this->isFollowing($eOperation['financialYear']))
			) {
				continue;
			}

			$balances[$eOperation['accountLabel']][] = ['date' => $eOperation['date'], 'amount' => $eOperation->getSignedAmount()];

			if(
				$eOperation['isOpening'] or
				$eOperation['type'] !== Operation::DEBIT or
				in_array(substr((string)$eOperation['hash'], -1), self::HASH_LETTERS_EXCLUDED, TRUE)
			) {
				continue;
			}

			$cOperationIncome = array_filter($groups[self::getGroupKey($eOperation)], fn(Operation $eOperationGroup) => self::getNature($eOperationGroup['accountLabel']) === self::NATURE_SALE);
			$income = array_sum(array_map(fn(Operation $eOperationGroup) => -$eOperationGroup->getSignedAmount(), $cOperationIncome));

			if($income <= 0.0) {
				continue;
			}

			$share = min(1.0, $eOperation['amount'] / $income);

			foreach($cOperationIncome as $eOperationIncome) {
				$grants[$eOperation['accountLabel']][substr($eOperation['date'], 0, 4)][] = [
					'eFinancialYear' => $eOperation['financialYear'],
					'date' => $eOperation['date'],
					'accountNumber' => $eOperationIncome['accountNumber'],
					'accountLabel' => $eOperationIncome['accountLabel'],
					'amount' => -$eOperationIncome->getSignedAmount() * $share,
				];
			}

		}

		foreach($grants as $accountLabel => $grantsByYear) {

			foreach($grantsByYear as $year => $lines) {

				$balance = array_sum(array_column(array_filter($balances[$accountLabel], fn(array $movement) => $movement['date'] <= IncomeBookLib::getEndDate($year)), 'amount'));
				$recorded = array_sum(array_column($lines, 'amount'));
				$left = round(min($recorded, max($balance, 0.0)), 2);

				if($left <= 0.0) {
					continue;
				}

				foreach($lines as $line) {
					$this->lines['grants'][] = ['amount' => round($line['amount'] * $left / $recorded, 2)] + $line;
				}

			}

		}

	}

	/**
	 * Les aides encaissées qu'aucun produit ne compte cette année-là, dites à côté du total. « l'ensemble des sommes effectivement
	 * encaissées au cours de l'année civile » (BOI-BA-REG-10-20-10 § 80) les comprend, et la classe 7 ne les voit pas quand leur
	 * versement solde un compte de tiers. Aucun texte ne dit comment les reconnaître dans des écritures : ce qui suit est déduit.
	 *
	 * Une aide se prouve par une écriture sans argent où un compte de `GRANT_THIRD_CLASSES` fait face à un 74 que le seuil retient. Ce qui
	 * en reste dû est son montant moins ses versements, jamais le solde du compte, qu'une extourne remet à zéro. Un versement paie :
	 * - l'aide du même compte, constatée avant lui ou au plus tard l'année suivante, une avance comptant quand elle est reçue ;
	 * - l'aide que l'ouverture reprend au même compte de l'État, dans la limite de ce qu'elle reporte, sauf si ce compte a servi à un 13 ;
	 * - au 467 et au 468, l'aide d'un autre compte dont une ligne, ou le tout, a au centime le total versé ce jour-là, si elle est seule.
	 * Versée au produit, elle est comptée : la même somme reçue ensuite sur un compte de tiers n'est plus la sienne. Le solde du premier
	 * jour contre un compte courant ne dit pas un versement, et reste à vérifier comme celui d'un client (`drawOpened()`).
	 *
	 * L'aide que la classe 7 compte à sa constatation quitte cette année-là pour celle de son versement. Un versement partiel sur un autre
	 * compte, et l'aide reprise au 467 ou au 468 sans être extournée, ne se voient pas.
	 */
	private function readUncounted(\Collection $cOperationThirdParty, array $groups): void {

		['grants' => $grants, 'reversals' => $reversals, 'losses' => $losses, 'payments' => $payments, 'invested' => $invested] = $this->getGrantMovements($groups);

		$opened = $this->readGrantReversals($grants, $reversals, $this->getOpenedGrants($cOperationThirdParty));

		foreach($opened as $financialYearId => $openedByAccount) {
			foreach($openedByAccount as $accountLabel => $amount) {
				if(
					$amount > 0.0 and
					\account\AccountLabelLib::isFromClasses((string)$accountLabel, self::GRANT_STATE_CLASSES) and
					isset($invested[$accountLabel]) === FALSE
				) {
					$grants[] = ['isOpened' => TRUE] + self::getGrant((string)$accountLabel, $this->cFinancialYear[$financialYearId]['startDate'], [$amount]);
				}
			}
		}

		foreach($losses as ['eOperation' => $eOperation, 'amount' => $amount]) {
			self::cancelGrants($grants, $eOperation, $amount, isRead: FALSE);
		}

		usort($payments, fn(array $payment1, array $payment2) => [$payment1['eOperation']['date'], $payment1['eOperation']['id']] <=> [$payment2['eOperation']['date'], $payment2['eOperation']['id']]);

		$days = [];

		foreach($payments as $payment) {
			$days[$payment['eOperation']['date'].'-'.$payment['eOperation']['accountLabel'].'-'.(int)$payment['isUnproven']][] = $payment;
		}

		foreach($days as $paymentsOfDay) {

			if($paymentsOfDay[0]['isIncome']) {

				foreach($paymentsOfDay as ['eOperation' => $eOperation, 'amount' => $amount]) {

					$position = self::getGrantPaidAsIncome($grants, $eOperation, $amount);

					if($position !== NULL) {
						self::takeGrant($grants[$position], $amount);
					}

				}

				continue;

			}

			$isUnproven = $paymentsOfDay[0]['isUnproven'];
			$rest = 0.0;

			foreach($paymentsOfDay as ['eOperation' => $eOperation, 'amount' => $amount]) {

				$left = $amount;

				while($left > 0.0 and ($position = self::getPaidGrant($grants, $eOperation, $left)) !== NULL) {
					$taken = self::takeGrant($grants[$position], $left);
					$left = round($left - $taken, 2);

					if($isUnproven and ($grants[$position]['isOpened'] or $grants[$position]['date'] < $eOperation['date'])) {
						$this->addUncounted($eOperation, $taken, self::UNCOUNTED_TO_CHECK);
					} else {
						$this->addGrantPayment($eOperation, $taken, $grants[$position], $grants[$position]['isOpened'] ? self::UNCOUNTED_OPENED : self::UNCOUNTED_GRANT);
					}

				}

				$rest = round($rest + $left, 2);

			}

			$eOperation = $paymentsOfDay[0]['eOperation'];

			if($rest <= 0.0) {
				continue;
			}

			if(\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], self::GRANT_STATE_CLASSES)) {

				// Le financement d'un investissement n'entre pas au seuil
				if(isset($invested[$eOperation['accountLabel']]) === FALSE) {
					$this->addUncounted($eOperation, $rest, self::UNCOUNTED_TO_CHECK);
				}

				continue;

			}

			if($rest !== round(array_sum(array_column($paymentsOfDay, 'amount')), 2)) {
				continue;
			}

			$matches = self::getGrantsOfAmount($grants, $eOperation, $rest);

			if(count($matches) === 1 and $isUnproven === FALSE) {
				$position = $matches[0];
				self::takeGrant($grants[$position], $rest);
				$this->addGrantPayment($eOperation, $rest, $grants[$position], self::UNCOUNTED_AMOUNT);
			} else if($matches !== []) {
				$this->addUncounted($eOperation, $rest, self::UNCOUNTED_TO_CHECK);
			}

		}

		foreach($grants as $grant) {
			$this->addGrantAccrual($grant);
		}

		usort($this->lines['uncounted'], fn(array $line1, array $line2) => [$line1['date'], $line1['eOperation']['id']] <=> [$line2['date'], $line2['eOperation']['id']]);

	}

	/**
	 * Ce qu'une constatation, son extourne et ses annulations changent aux recettes sans que rien soit reçu ni rendu. Dans la même année,
	 * elles s'annulent. Le reste d'une aide jamais versée quitte son année sans arriver dans une autre.
	 */
	private function addGrantAccrual(array $grant): void {

		$isCancelled = $grant['eOperationReversal']->notEmpty();

		if($isCancelled and $grant['isRead'] and substr($grant['eOperationReversal']['date'], 0, 4) === substr($grant['date'], 0, 4)) {
			return;
		}

		if($isCancelled) {
			$this->addUncounted($grant['eOperationReversal'], $grant['amount'], self::UNCOUNTED_REVERSAL);
		}

		if($grant['isRead'] === FALSE) {
			return;
		}

		$early = $isCancelled ? $grant['amount'] : round($grant['amount'] - $grant['received'], 2);

		foreach($grant['cancellations'] as ['eOperation' => $eOperation, 'amount' => $amount]) {
			if(substr($eOperation['date'], 0, 4) === substr($grant['date'], 0, 4)) {
				$early = round($early - $amount, 2);
			} else {
				$this->addUncounted($eOperation, $amount, self::UNCOUNTED_REVERSAL);
			}
		}

		if($early > 0.0) {
			$this->addUncounted($grant['eOperation'], -$early, self::UNCOUNTED_ACCRUED);
		}

	}

	/**
	 * Les aides constatées, leurs extournes, ce qui en est perdu, ce qui est versé sur leurs comptes ou au produit, et les comptes qui ont
	 * servi à un financement d'investissement.
	 */
	private function getGrantMovements(array $groups): array {

		$movements = ['grants' => [], 'reversals' => [], 'losses' => [], 'payments' => [], 'invested' => []];

		foreach($groups as $operations) {

			// L'ouverture et la clôture écrivent plusieurs aides en un seul groupe, sans rien verser
			$isClosing = in_array(substr((string)$operations[0]['hash'], -1), self::HASH_LETTERS_EXCLUDED, TRUE);
			$cOperationGrant = array_filter($operations, fn(Operation $eOperation) => \account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], self::GRANT_THIRD_CLASSES));

			$moneys = array_filter($operations, fn(Operation $eOperation) => \account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], ['5', ...self::OWNER_CLASSES]));

			if($moneys !== [] and $isClosing === FALSE) {

				foreach($operations as $eOperation) {
					if($eOperation['type'] === Operation::CREDIT and $this->isGrantIncome($eOperation)) {
						$movements['payments'][] = ['eOperation' => $eOperation, 'amount' => $eOperation['amount'], 'isIncome' => TRUE, 'isUnproven' => FALSE];
					}
				}

				$isUnproven = (
					$operations[0]['date'] === $this->cFinancialYear[$operations[0]['financialYear']['id']]['startDate'] and
					array_any($operations, fn(Operation $eOperation) => (self::getNature($eOperation['accountLabel']) === self::NATURE_TREASURY or $this->isRetainedSale($eOperation))) === FALSE
				);

				$received = array_sum(array_map(fn(Operation $eOperation) => max($eOperation->getSignedAmount(), 0.0), $moneys));
				$credits = [];

				foreach($cOperationGrant as $eOperation) {
					if($eOperation['type'] === Operation::CREDIT) {
						$credits[] = ['eOperation' => $eOperation, 'left' => $eOperation['amount']];
					}
				}

				foreach(self::draw($credits, $received) as ['eOperation' => $eOperation, 'amount' => $amount]) {
					$movements['payments'][] = ['eOperation' => $eOperation, 'amount' => $amount, 'isIncome' => FALSE, 'isUnproven' => $isUnproven];
				}

				continue;

			}

			if($cOperationGrant === []) {
				continue;
			}

			if($isClosing === FALSE and array_any($operations, fn(Operation $eOperation) => \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::GRANT_ASSET_CLASS))) {

				foreach($cOperationGrant as $eOperation) {
					$movements['invested'][$eOperation['accountLabel']] = TRUE;
				}

				continue;

			}

			// Une pénalité due à l'État est au 671 elle aussi, et ne dit pas l'aide perdue
			$isLost = fn(Operation $eOperation) => (self::getNature($eOperation['accountLabel']) === self::NATURE_LOSS and \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], self::EXCEPTIONAL_LOSS_CLASS) === FALSE);
			$lost = $isClosing ? 0.0 : array_sum(array_map(fn(Operation $eOperation) => $isLost($eOperation) ? max($eOperation->getSignedAmount(), 0.0) : 0.0, $operations));

			if($lost > 0.0) {
				$credits = array_map(fn(Operation $eOperation) => ['eOperation' => $eOperation, 'left' => max(-$eOperation->getSignedAmount(), 0.0)], $cOperationGrant);
				array_push($movements['losses'], ...self::draw($credits, $lost));
			}

			$cOperationIncome = array_values(array_filter($operations, $this->isGrantIncome(...)));

			foreach([Operation::DEBIT => Operation::CREDIT, Operation::CREDIT => Operation::DEBIT] as $type => $typeIncome) {

				$thirds = array_values(array_filter($cOperationGrant, fn(Operation $eOperation) => $eOperation['type'] === $type));
				$incomes = array_values(array_filter($cOperationIncome, fn(Operation $eOperation) => $eOperation['type'] === $typeIncome));

				if($thirds === [] or $incomes === []) {
					continue;
				}

				$total = round(array_sum(array_map(fn(Operation $eOperation) => $eOperation['amount'], $thirds)), 2);
				$income = round(array_sum(array_map(fn(Operation $eOperation) => $eOperation['amount'], $incomes)), 2);
				$isRead = $this->isIncomeRead($incomes[0]);
				$accounts = array_values(array_unique(array_map(fn(Operation $eOperation) => $eOperation['accountLabel'], $incomes)));

				sort($accounts);

				foreach($thirds as $eOperation) {

					$amount = $isClosing ? $eOperation['amount'] : round($eOperation['amount'] * min(1.0, $income / $total), 2);

					if($type === Operation::CREDIT) {
						$movements['reversals'][] = ['eOperation' => $eOperation, 'amount' => $amount, 'accounts' => $accounts, 'isClosing' => $isClosing, 'isRead' => $isRead];
						continue;
					}

					$lines = (count($thirds) === 1 and $total === $income) ? array_map(fn(Operation $eOperationIncome) => $eOperationIncome['amount'], $incomes) : [$amount];

					$movements['grants'][] = ['eOperation' => $eOperation, 'accounts' => $accounts, 'isRead' => $isRead] + self::getGrant($eOperation['accountLabel'], $eOperation['date'], $lines);

				}

			}

		}

		return $movements;

	}

	/** @param float[] $lines ce qui reste dû de chaque ligne de produit */
	private static function getGrant(string $accountLabel, string $date, array $lines): array {

		return [
			'accountLabel' => $accountLabel,
			'date' => $date,
			'amount' => round(array_sum($lines), 2),
			'lines' => $lines,
			// Ce que l'année où la classe 7 la compte en a reçu sur un compte de tiers
			'received' => 0.0,
			'isRead' => FALSE,
			'isOpened' => FALSE,
			'isReversed' => FALSE,
			// Ce que la classe 7 lit d'une annulation, qui n'est pas une extourne : l'aide n'est plus due pour ce montant
			'cancellations' => [],
			// La seule extourne que la classe 7 lit
			'eOperationReversal' => new Operation(),
		];

	}

	/** Le 74 que le seuil du micro-BA retient : ni la quote-part au 747, ni le remboursement forfaitaire de TVA. */
	private function isGrantIncome(Operation $eOperation): bool {

		return (
			\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], (string)\account\AccountSetting::PRODUCT_SUBVENTION_ACCOUNT_CLASS) and
			\overview\ThresholdLib::isMicroBaRetained($eOperation['accountLabel'], $this->cFinancialYear[$eOperation['financialYear']['id']]->isAgriculturalPlan()) !== FALSE and
			$this->isCollected($eOperation['financialYear'], $eOperation['accountNumber'])
		);

	}

	/** Le seuil lit-il ce produit écrit sans argent ? Ni aux groupes de l'ouverture et de la clôture, ni dans un journal extournable. */
	private function isIncomeRead(Operation $eOperation): bool {

		if(in_array(substr((string)$eOperation['hash'], -1), self::HASH_LETTERS_EXCLUDED, TRUE)) {
			return FALSE;
		}

		if($eOperation['journalCode']->empty()) {
			return TRUE;
		}

		return JournalCodeLib::deferred()->contains(fn(JournalCode $eJournalCode) => ($eJournalCode->is($eOperation['journalCode']) and $eJournalCode['isReversable'])) === FALSE;

	}

	/** Ce que chaque ouverture reprend au débit des comptes d'aides, par exercice puis par compte, sauf quand elle redit un exercice lu. */
	private function getOpenedGrants(\Collection $cOperationThirdParty): array {

		$opened = [];

		foreach($cOperationThirdParty as $eOperation) {

			if(
				$eOperation['isOpening'] and
				\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], self::GRANT_THIRD_CLASSES) and
				$this->isFollowing($eOperation['financialYear']) === FALSE
			) {
				$opened[$eOperation['financialYear']['id']][$eOperation['accountLabel']] = round(($opened[$eOperation['financialYear']['id']][$eOperation['accountLabel']] ?? 0.0) + $eOperation->getSignedAmount(), 2);
			}

		}

		return $opened;

	}

	/**
	 * Rapproche chaque extourne de la dernière aide constatée au même compte de tiers, au même compte de produit et du même montant : un
	 * seul des trois qui diffère, et c'est une vraie annulation, qui réduit ce qui reste dû de l'aide du même compte de tiers. Celle que la
	 * classe 7 lit passe avant celle de l'ouverture, qui a pu extourner la même aide. Celle du premier jour dont aucune constatation n'est
	 * en base, parce qu'aucun exercice ne finit la veille, retire son montant à d'autres recettes, que l'aide soit versée ensuite ou non.
	 * Elle n'excède pas ce que l'ouverture reprend au même compte : au-delà, c'est une correction, et elle reste lue. L'aide qu'elle
	 * extourne reste due, à verser au produit ou au compte de tiers.
	 *
	 * @return array ce que les ouvertures reprennent encore une fois ces extournes ôtées
	 */
	private function readGrantReversals(array &$grants, array $reversals, array $opened): array {

		$reversalsOfOpening = [];

		usort($reversals, fn(array $reversal1, array $reversal2) => $reversal2['isRead'] <=> $reversal1['isRead']);

		foreach($reversals as $reversal) {

			$eOperation = $reversal['eOperation'];

			$dates = array_map(fn(array $grant) => $grant['date'], array_filter($grants, fn(array $grant) => (
				$grant['isReversed'] === FALSE and
				$grant['accountLabel'] === $eOperation['accountLabel'] and
				$grant['amount'] === $reversal['amount'] and
				// L'ouverture extourne en un groupe des aides de plusieurs comptes de produit
				($reversal['isClosing'] ? array_diff($grant['accounts'], $reversal['accounts']) === [] : $grant['accounts'] === $reversal['accounts']) and
				$grant['date'] <= $eOperation['date']
			)));

			if($dates !== []) {
				$position = array_search(max($dates), $dates, TRUE);
				$grants[$position]['isReversed'] = TRUE;
				$grants[$position]['eOperationReversal'] = $reversal['isRead'] ? $eOperation : new Operation();
			} else if($eOperation['date'] === $this->cFinancialYear[$eOperation['financialYear']['id']]['startDate'] and $this->hasFinancialYearBefore($eOperation['financialYear']) === FALSE) {
				$reversalsOfOpening[$eOperation['financialYear']['id']][$eOperation['accountLabel']][] = $reversal;
			} else if($reversal['isRead']) {
				self::cancelGrants($grants, $eOperation, $reversal['amount'], isRead: TRUE);
			}

		}

		foreach($reversalsOfOpening as $financialYearId => $reversalsByAccount) {

			foreach($reversalsByAccount as $accountLabel => $reversalsOfAccount) {

				$left = round(($opened[$financialYearId][$accountLabel] ?? 0.0) - array_sum(array_column($reversalsOfAccount, 'amount')), 2);

				if($left < 0.0) {
					continue;
				}

				$opened[$financialYearId][$accountLabel] = $left;

				foreach($reversalsOfAccount as ['eOperation' => $eOperation, 'amount' => $amount, 'isRead' => $isRead]) {
					$grants[] = ['isOpened' => TRUE, 'isReversed' => TRUE, 'eOperationReversal' => $isRead ? $eOperation : new Operation()] + self::getGrant($eOperation['accountLabel'], $eOperation['date'], [$amount]);
				}

			}

		}

		return $opened;

	}

	/** Ce qu'une annulation ou une perte ôte à ce qui reste dû au même compte : à l'aide de son montant d'abord, puis à la dernière. */
	private static function cancelGrants(array &$grants, Operation $eOperation, float $amount, bool $isRead): void {

		while($amount > 0.0) {

			$owed = array_filter($grants, fn(array $grant) => (
				$grant['isReversed'] === FALSE and
				$grant['accountLabel'] === $eOperation['accountLabel'] and
				$grant['date'] <= $eOperation['date'] and
				array_sum($grant['lines']) > 0.0
			));

			if($owed === []) {
				return;
			}

			uasort($owed, fn(array $grant1, array $grant2) => [self::getGrantAmounts($grant2, $amount) > 0, $grant2['date']] <=> [self::getGrantAmounts($grant1, $amount) > 0, $grant1['date']]);

			$position = array_key_first($owed);
			$taken = self::takeGrant($grants[$position], $amount);
			$amount = round($amount - $taken, 2);

			if($isRead) {
				$grants[$position]['cancellations'][] = ['eOperation' => $eOperation, 'amount' => $taken];
			}

		}

	}

	/** Un exercice en base, au livre des recettes compris, finit-il la veille de celui-ci ? */
	private function hasFinancialYearBefore(\financialYear\FinancialYear $eFinancialYear): bool {

		$dayBefore = date('Y-m-d', strtotime($this->cFinancialYear[$eFinancialYear['id']]['startDate'].' - 1 day'));

		return $this->cFinancialYear->contains(fn(\financialYear\FinancialYear $eFinancialYearBefore) => $eFinancialYearBefore['endDate'] === $dayBefore);

	}

	/**
	 * L'aide que paie un versement au même compte : une aide extournée passe après les autres, son versement ayant pu s'écrire en
	 * produit ; puis celle qui n'est pas encore constatée. À égalité, celle de ce montant, puis la plus ancienne.
	 */
	private static function getPaidGrant(array $grants, Operation $eOperation, float $amount): ?int {

		$yearNext = (int)substr($eOperation['date'], 0, 4) + 1;

		$grants = array_filter($grants, fn(array $grant) => (
			$grant['accountLabel'] === $eOperation['accountLabel'] and
			array_sum($grant['lines']) > 0.0 and
			($grant['date'] <= $eOperation['date'] or ($grant['isOpened'] === FALSE and (int)substr($grant['date'], 0, 4) <= $yearNext))
		));

		$getRank = fn(array $grant) => [$grant['isReversed'], $grant['date'] > $eOperation['date'], self::getGrantAmounts($grant, $amount) === 0, $grant['date']];

		uasort($grants, fn(array $grant1, array $grant2) => $getRank($grant1) <=> $getRank($grant2));

		return array_key_first($grants);

	}

	/** L'aide déjà constatée ou reprise qu'un versement au produit a payée, à son montant : son compte de produit change parfois entre les deux. */
	private static function getGrantPaidAsIncome(array $grants, Operation $eOperation, float $amount): ?int {

		$grants = array_filter($grants, fn(array $grant) => ($grant['date'] <= $eOperation['date'] and self::getGrantAmounts($grant, $amount) > 0));

		uasort($grants, fn(array $grant1, array $grant2) => [$grant2['isReversed'], $grant1['date']] <=> [$grant1['isReversed'], $grant2['date']]);

		return array_key_first($grants);

	}

	/** Combien de fois ce montant est exactement celui d'une ligne encore due de l'aide, ou de l'aide entière. */
	private static function getGrantAmounts(array $grant, float $amount): int {

		$lines = array_filter($grant['lines']);

		return count(array_keys($lines, $amount, TRUE)) + ((count($lines) > 1 and round(array_sum($lines), 2) === $amount) ? 1 : 0);

	}

	/** Les aides déjà constatées sur un autre compte dont une ligne, ou le tout, a ce montant : une position par ligne trouvée. */
	private static function getGrantsOfAmount(array $grants, Operation $eOperation, float $amount): array {

		$matches = [];

		foreach($grants as $position => $grant) {
			// Reprise sans être extournée, rien ne dit que ce soit une aide
			if(($grant['isOpened'] === FALSE or $grant['isReversed']) and $grant['accountLabel'] !== $eOperation['accountLabel'] and $grant['date'] <= $eOperation['date']) {
				array_push($matches, ...array_fill(0, self::getGrantAmounts($grant, $amount), $position));
			}
		}

		return $matches;

	}

	/** Prend un versement à l'aide, d'abord à la ligne de son montant. */
	private static function takeGrant(array &$grant, float $amount): float {

		$line = array_search($amount, $grant['lines'], TRUE);

		if($line !== FALSE) {
			$grant['lines'][$line] = 0.0;
			return $amount;
		}

		$left = $amount;

		foreach($grant['lines'] as $line => $due) {
			$taken = min($due, $left);
			$grant['lines'][$line] = round($due - $taken, 2);
			$left = round($left - $taken, 2);
		}

		return round($amount - $left, 2);

	}

	/** Le versement d'une aide que la classe 7 a comptée cette année-là ne manque pas. */
	private function addGrantPayment(Operation $eOperation, float $amount, array &$grant, string $form): void {

		$yearCounted = ($grant['isRead'] and $grant['eOperationReversal']->empty()) ? (int)substr($grant['date'], 0, 4) : NULL;

		if($yearCounted === (int)substr($eOperation['date'], 0, 4)) {
			$grant['received'] = round($grant['received'] + $amount, 2);
		} else {
			$this->addUncounted($eOperation, $amount, $form, $yearCounted);
		}

	}

	private function addUncounted(Operation $eOperation, float $amount, string $form, ?int $yearCounted = NULL): void {

		$this->lines['uncounted'][] = [
			'eFinancialYear' => $eOperation['financialYear'],
			'date' => $eOperation['date'],
			'amount' => $amount,
			'form' => $form,
			'yearCounted' => $yearCounted,
			'eOperation' => $eOperation,
		];

	}

}
?>
