<?php
namespace securing;

class SignatureLib {

	public static function sign(\structure\Structure $eStructure, string $source, int $reference, array $data): void {

		\structure\StructureLib::connectDatabase($eStructure);

		// Construit avant le verrou : une donnée qui ne se sérialise pas lève ici, sans rien tenir
		$e = new Signature([
			'source' => $source,
			'reference' => $reference,
			'data' => serialize($data),
		]);

		Signature::model()->beginTransaction();

		try {

			// Le premier maillon de la table se tient avant tout le reste, quelle que soit la source : toutes les
			// signatures d'une même structure se suivent, caisse et vente confondues, et celle qui attend y bute sans rien
			// tenir. Sans lui, deux transactions tiennent ensemble l'intervalle d'une source vide, ou l'une revient, pour sa
			// seconde source, sur un maillon que tient celle qui l'attend, et elles s'interbloquent. Chaque structure ayant
			// sa base, aucune n'attend une autre. Une table encore vide n'a rien à tenir : deux toutes premières signatures
			// simultanées s'y interbloquent.
			//
			// Le verrou dure jusqu'à la fin de la transaction la plus externe, pas jusqu'au commit() ci-dessous :
			// la pile de transactions est commune à toutes les bases d'un serveur, et une vente se signe depuis
			// SaleLib::recalculate(), dans la transaction de celui qui écrit la vente. Toutes les écritures de ventes
			// signées d'une structure se suivent donc une à une, de la signature à la fin de la transaction appelante.
			Signature::model()
				->sort([
					'id' => SORT_ASC
				])
				->option('for-update')
				->getValue('id');

			// Lecture sans verrou, qui ne donne que le point de départ : un maillon périmé convient, la lecture
			// verrouillante rend ceux qui le suivent
			$signatureStart = Signature::model()
				->whereSource($source)
				->sort([
					'id' => SORT_DESC
				])
				->getValue('id') ?? 0;

			// Le maillon à chaîner ne se lit que par une lecture verrouillante, qui rend la dernière ligne validée :
			// la vue de la transaction appelante est antérieure à l'attente, et une lecture simple y rendrait le
			// maillon d'avant, sur lequel la chaîne fourcherait sans erreur
			$cSignatureLocked = Signature::model()
				->select(['reference', 'data', 'hmac'])
				->whereSource($source)
				->whereId('>=', $signatureStart)
				->sort([
					'id' => SORT_ASC
				])
				->option('for-update')
				->getCollection();

			$eSignatureLast = $cSignatureLocked->empty() ? new Signature() : $cSignatureLocked->last();

			// Pour la même raison, la dernière signature de la référence se lit d'abord parmi les maillons verrouillés :
			// celle qu'un autre a validée pendant l'attente s'y trouve, et la vue de l'appelant l'ignore
			$dataBefore = NULL;
			$found = FALSE;

			foreach($cSignatureLocked as $eSignatureLocked) {

				if($eSignatureLocked['reference'] === $reference) {
					$dataBefore = $eSignatureLocked['data'];
					$found = TRUE;
				}

			}

			if($found === FALSE) {

				$dataBefore = Signature::model()
					->whereSource($source)
					->whereReference($reference)
					->sort([
						'id' => SORT_DESC
					])
					->getValue('data');

			}

			if($dataBefore !== $e['data']) {

				$e['key'] = count(\main\MainSetting::$hmacKeys) - 1;

				$e['hmacChained'] = $eSignatureLast->empty() ? NULL : $eSignatureLast['hmac'];

				$e['hmac'] = self::getHmac($e);

				Signature::model()->insert($e);

				SignatureTailLib::synchronize($source, $e['hmac']);

			}

			Signature::model()->commit();

		} catch(\Throwable $exception) {

			// Un échec sous le verrou le rend : un processus qui signe pour plusieurs ventes à la suite tiendrait
			// sinon le dernier maillon jusqu'à sa fin. rollBack() vide la pile entière, transaction de l'appelant
			// comprise, qui n'a de toute façon plus rien à valider
			Signature::model()->rollBack();

			throw $exception;

		}

	}

	public static function getHmac(Signature $e) {

		$e->expects(['data', 'hmacChained', 'key']);

		return hash_hmac(
			'sha256',
			$e['hmacChained'].':'.$e['data'],
			\main\MainSetting::$hmacKeys[$e['key']]
		);

	}

}
