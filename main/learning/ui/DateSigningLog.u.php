<?php
namespace learning;

/**
 * Le journal d'audit de l'émargement électronique : ses libellés et son export en CSV.
 */
class DateSigningLogUi {

	/**
	 * Le journal en CSV, une ligne par événement dans l'ordre de la chaîne : chaque ligne porte son
	 * empreinte et celle de la précédente, que la suivante a hachée. Les codes du détail
	 * (`DateSignatureLib::getLogDetails()`, et les autres écritures du journal) se rangent dans leurs
	 * colonnes, le reste en clair dans « Détail ». Les valeurs partent brutes : le tableur ne lit pas de
	 * HTML, et `\util\CsvLib::toCsv()` neutralise les formules.
	 */
	public function getExport(\Collection $cDateSigningLog, \Collection $cDateEnrollment): array {

		$lines = [[
			s("Heure"),
			s("Événement"),
			s("Acteur"),
			s("Personne"),
			s("Demi-journée"),
			s("Voie"),
			s("Rattrapage"),
			s("Raison"),
			s("Détail"),
			s("Adresse IP"),
			s("Appareil"),
			s("Empreinte"),
			s("Empreinte précédente"),
		]];

		$names = [];

		foreach($cDateEnrollment as $eDateEnrollment) {
			$names[$eDateEnrollment['id']] = $eDateEnrollment->getSignerName();
		}

		$hashPrevious = '';

		foreach($cDateSigningLog as $eDateSigningLog) {

			$halfDay = '';
			$via = '';
			$late = ($eDateSigningLog['event'] === DateSigningLog::SIGN) ? s("non") : '';
			$reason = '';
			$details = [];

			foreach(($eDateSigningLog['details'] === NULL) ? [] : explode('|', $eDateSigningLog['details']) as $code) {

				if(preg_match('/^([0-9]{4}-[0-9]{2}-[0-9]{2}) (morning|afternoon)$/', $code, $match) === 1) {
					$halfDay = $match[1].' '.(($match[2] === 'morning') ? s("matin") : s("après-midi"));
				} else if(in_array($code, [DateSignature::LINK, DateSignature::CODE, DateSignature::DEVICE], TRUE)) {
					$via = DateSignatureUi::p('via')->values[$code];
				} else if($code === 'late') {
					$late = s("oui");
				} else if(str_starts_with($code, 'reason:')) {
					$reason = substr($code, 7);
				} else {
					$details[] = self::getDetail($code);
				}

			}

			$lines[] = [
				str_replace(' ', 'T', $eDateSigningLog['createdAt']),
				self::p('event')->values[$eDateSigningLog['event']],
				$eDateSigningLog['actor'],
				// Une personne identifiée qui n'a ni place confirmée ni signature n'est pas sur la feuille : l'acteur la nomme
				$eDateSigningLog['dateEnrollment']->empty() ? '' : ($names[$eDateSigningLog['dateEnrollment']['id']] ?? ''),
				$halfDay,
				$via,
				$late,
				$reason,
				implode(', ', $details),
				$eDateSigningLog['ip'],
				$eDateSigningLog['device'],
				$eDateSigningLog['hash'],
				$hashPrevious,
			];

			$hashPrevious = $eDateSigningLog['hash'];

		}

		return $lines;

	}

	protected static function getDetail(string $code): string {

		if(str_starts_with($code, 'sha256:')) {
			return s("empreinte {value}", substr($code, 7));
		} else if(str_starts_with($code, 'mails:')) {
			return s("{value} e-mail(s)", (int)substr($code, 6));
		} else if(str_starts_with($code, 'attended:')) {
			return s("{value} présence(s) attestée(s)", (int)substr($code, 9));
		}

		return match($code) {
			'typed' => s("rien tracé, le nom tient lieu de signature"),
			'drawn' => s("tracée"),
			Date::ELECTRONIC => s("signature électronique"),
			Date::PAPER => s("feuille papier"),
			'pdf' => s("feuille signée en PDF"),
			'csv' => s("journal en CSV"),
			default => $code,
		};

	}

	public static function p(string $property): \PropertyDescriber {

		$d = DateSigningLog::model()->describer($property, [
			'event' => s("Événement"),
		]);

		switch($property) {

			case 'event' :
				$d->values = [
					DateSigningLog::MODE => s("Mode d'émargement changé"),
					DateSigningLog::MAIL => s("Liens envoyés par e-mail"),
					DateSigningLog::IDENTIFY => s("Identification par le code"),
					DateSigningLog::IDENTIFY_FAILED => s("Identification refusée"),
					DateSigningLog::SIGN => s("Signature"),
					DateSigningLog::CLOSE => s("Clôture et contresignature"),
					DateSigningLog::EXPORT => s("Téléchargement"),
				];
				break;

		}

		return $d;

	}

}
?>
