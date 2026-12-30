<?php
namespace learning;

/**
 * Le journal d'audit de l'émargement électronique d'une date, que l'art. 14 des conditions générales
 * de VIVEA demande complet : chaque geste y entre avec son heure (`\Clock`), son auteur, l'adresse IP
 * et le navigateur d'où il vient.
 *
 * Le journal ne s'écrit qu'en ajout. Chaque ligne porte l'empreinte SHA-256 de la précédente de sa date
 * et de son propre contenu, si bien qu'une ligne retirée, insérée ou modifiée en base rompt la chaîne,
 * que `verify()` relit. `update()` et `delete()` refusent ; seule la passe qui anonymise les
 * inscriptions efface le journal d'une date, en entier (`deleteByDate()`).
 *
 * L'écrivain tient le verrou de la date (`DateSignatureLib::lock()`) : deux lignes écrites en même temps
 * liraient la même précédente et fourcheraient la chaîne.
 */
class DateSigningLogLib extends DateSigningLogCrud {

	const DEVICE_MAX = 250;

	public static function add(Date $eDate, string $event, string $actor, DateEnrollment $eDateEnrollment = new DateEnrollment(), ?string $details = NULL): DateSigningLog {

		$eDateSigningLogPrevious = DateSigningLog::model()
			->select(['hash'])
			->whereDate($eDate)
			->sort(['id' => SORT_DESC])
			->get();

		$e = new DateSigningLog([
			'date' => $eDate,
			'event' => $event,
			'dateEnrollment' => $eDateEnrollment,
			'user' => \user\ConnectionLib::getOnline(),
			'actor' => mb_substr($actor, 0, 200),
			'details' => ($details === NULL) ? NULL : mb_substr($details, 0, 250),
			'ip' => self::getIp(),
			'device' => self::getDevice(),
			'createdAt' => \Clock::datetime(),
		]);

		$e['hash'] = self::getHash($eDateSigningLogPrevious->empty() ? '' : $eDateSigningLogPrevious['hash'], $e);

		parent::create($e);

		return $e;

	}

	/**
	 * Le contenu d'une ligne qui entre dans son empreinte, dans un ordre fixe.
	 */
	public static function getHash(string $previous, DateSigningLog $e): string {

		return hash('sha256', $previous.json_encode([
			$e['date']['id'],
			$e['event'],
			$e['dateEnrollment']->empty() ? NULL : $e['dateEnrollment']['id'],
			$e['user']->empty() ? NULL : $e['user']['id'],
			$e['actor'],
			$e['details'],
			$e['ip'],
			$e['device'],
			$e['createdAt'],
		], JSON_UNESCAPED_UNICODE));

	}

	public static function getByDate(Date $eDate): \Collection {

		return DateSigningLog::model()
			->select(DateSigningLog::getSelection())
			->whereDate($eDate)
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	/**
	 * La date est passée un jour à la signature électronique : ce passage ouvre son journal
	 * (`DateLib::switchSigning()`), qu'un retour à la feuille papier garde.
	 */
	public static function existsByDate(Date $eDate): bool {

		return DateSigningLog::model()
			->whereDate($eDate)
			->exists();

	}

	/**
	 * La chaîne relue ligne à ligne depuis la première : rend FALSE dès qu'une empreinte ne suit pas de
	 * la précédente.
	 */
	public static function verify(\Collection $cDateSigningLog): bool {

		$previous = '';

		foreach($cDateSigningLog as $eDateSigningLog) {

			if(self::getHash($previous, $eDateSigningLog) !== $eDateSigningLog['hash']) {
				return FALSE;
			}

			$previous = $eDateSigningLog['hash'];

		}

		return TRUE;

	}

	public static function update(DateSigningLog $e, array $properties): void {
		throw new \Exception('The signing log of a date is append only');
	}

	public static function updateCollection(\Collection $c, DateSigningLog $e, array $properties): void {
		throw new \Exception('The signing log of a date is append only');
	}

	public static function delete(DateSigningLog $e): void {
		throw new \Exception('The signing log of a date is append only');
	}

	/**
	 * Le journal entier d'une date, avec ses signatures, à l'anonymisation de ses inscriptions : une
	 * écriture de masse, la seule que le journal admette, qui ne laisse aucune ligne dont la précédente
	 * manquerait.
	 */
	public static function deleteByDate(Date $eDate): void {

		DateSigningLog::model()
			->whereDate($eDate)
			->delete();

	}

	public static function getIp(): ?string {

		$ip = getIp();

		return ($ip === '') ? NULL : substr($ip, 0, 45);

	}

	public static function getDevice(): ?string {

		$device = $_SERVER['HTTP_USER_AGENT'] ?? '';

		return ($device === '') ? NULL : mb_substr($device, 0, self::DEVICE_MAX);

	}

}
?>
