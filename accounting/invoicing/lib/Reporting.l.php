<?php
namespace invoicing;

/**
 * La date limite pour déclarer les données de paiement d'un encaissement à la plateforme agréée.
 */
class ReportingLib {

	/**
	 * La date limite dépend du régime de TVA au jour déclaré (CGI, ann. IV, art. 41 septies P) :
	 * - réel normal, le 10 du mois suivant ;
	 * - réel simplifié, agricole compris, le 30 du mois suivant ;
	 * - franchise en base et remboursement forfaitaire, le 30 du mois qui suit deux mois civils, janvier et février
	 *   ensemble.
	 *
	 * Le 30 est ramené au dernier jour d'un mois plus court. Tant que la structure n'a pas dit son régime, la date la plus
	 * proche des trois est rendue : prévenir trop tôt ne fait rien perdre.
	 *
	 * La facture n'est pas connue ici : l'appelant écarte celles dont l'encaissement n'est pas encore à déclarer
	 * (`OutgoingEventLib::summarizeWaiting()`).
	 *
	 * @param string[] $dates Les jours d'encaissement, dont le nombre ne change pas celui des requêtes : une connexion
	 * expirée depuis deux mois en laisse des dizaines en attente
	 * @return string[] La date limite de chaque jour, aucune pour une structure qui ne déclare pas en France
	 */
	public static function getDeadlines(\structure\Structure $eStructure, array $dates): array {

		if($eStructure->isFrance() === FALSE or $dates === []) {
			return [];
		}

		$deadlines = [];

		foreach(\structure\ConfigurationLib::getConfigurationForDates($eStructure, 'hasVat', array_unique($dates)) as $date => $hasVat) {
			$deadlines[$date] = self::getDeadline($date, $hasVat);
		}

		return $deadlines;

	}

	private static function getDeadline(string $date, ?bool $hasVat): string {

		$firstDay = substr($date, 0, 7).'-01';

		if($hasVat === FALSE) {
			$isFirstMonth = ((int)substr($date, 5, 2) % 2 === 1);
			return self::getDayOfMonth($firstDay, $isFirstMonth ? 2 : 1, 30);
		}

		// NULL : la structure n'a pas répondu, son exercice manque ou n'a pas de régime de TVA
		return match($hasVat ? self::getVatSystem($date) : NULL) {
			\financialYear\FinancialYear::REEL_SIMPLIFIE, \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE => self::getDayOfMonth($firstDay, 1, 30),
			\financialYear\FinancialYear::REEL_NORMAL, NULL => self::getDayOfMonth($firstDay, 1, 10),
		};

	}

	private static function getVatSystem(string $date): ?string {

		$eFinancialYear = \financialYear\FinancialYearLib::getAll()
			->find(fn(\financialYear\FinancialYear $e) => $e['startDate'] <= $date and $e['endDate'] >= $date, limit: 1, default: new \financialYear\FinancialYear());

		return $eFinancialYear->empty() ? NULL : $eFinancialYear['vatSystem'];

	}

	/** Le jour demandé du mois qui suit de `$months` mois, ou son dernier jour. */
	private static function getDayOfMonth(string $firstDay, int $months, int $day): string {

		$month = strtotime($firstDay.' + '.$months.' months');

		return date('Y-m-', $month).min($day, (int)date('t', $month));

	}

}
?>
