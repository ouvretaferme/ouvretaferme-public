<?php
namespace quotation;

/**
 * Les réponses sans compte envoyées dans une collecte, et celles que le réseau en a exclues.
 *
 * Une ligne par réponse et par collecte : un nouvel envoi dans la même collecte avance sa date et
 * n'en ajoute pas. C'est ce qui fait qu'une réponse ne compte que dans la collecte dont elle a
 * ouvert l'adresse, même quand une autre collecte du réseau est ouverte le même jour. Une ligne
 * exclue (`excluded`) le reste quand la réponse envoie de nouveau : seul le réseau l'a posée.
 */
class CollectResponseLib extends CollectResponseCrud {

	/**
	 * Deux envois simultanés de la même réponse liraient tous deux l'absence de ligne, et le second
	 * lèverait sur la clé unique avec toute la grille : l'insertion ignore le doublon, et la date
	 * avance alors sur la ligne que l'autre envoi a posée.
	 */
	public static function answer(Collect $eCollect, Response $eResponse): void {

		$eCollectResponse = new CollectResponse([
			'collect' => $eCollect,
			'response' => $eResponse,
			'answeredAt' => new \Sql('NOW()'),
		]);

		$inserted = CollectResponse::model()
			->option('add-ignore')
			->insert($eCollectResponse);

		if($inserted === 0) {

			// Un tableau de valeurs : la ligne se désigne par la clé unique, son id n'est pas lu.
			CollectResponse::model()
				->whereCollect($eCollect)
				->whereResponse($eResponse)
				->update(['answeredAt' => new \Sql('NOW()')]);

		}

	}

	/**
	 * La date du dernier envoi de chaque réponse dans cette collecte, NULL pour celles qui n'y ont
	 * rien envoyé.
	 */
	public static function getAnswers(Collect $eCollect, \Collection $cResponse): array {

		$answered = array_fill_keys($cResponse->getIds(), NULL);

		if($cResponse->empty()) {
			return $answered;
		}

		$cCollectResponse = CollectResponse::model()
			->select(['response', 'answeredAt'])
			->whereCollect($eCollect)
			->whereResponse('IN', $cResponse->getIds())
			->whereExcluded(FALSE)
			->getCollection();

		foreach($cCollectResponse as $eCollectResponse) {
			$answered[$eCollectResponse['response']['id']] = $eCollectResponse['answeredAt'];
		}

		return $answered;

	}

	/**
	 * Pose sur chaque collecte `answeredByEmail` : une réponse sans compte, laissée à l'adresse de cet utilisateur, y a
	 * envoyé des prix depuis l'ouverture. C'est tout ce qui rattache sa réponse à un membre sans ferme.
	 *
	 * L'adresse d'un compte peut ne pas être vérifiée : ni les prix de cette réponse ni le lien qui les modifie ne se
	 * montrent à qui la porte. Une réponse que le réseau a exclue en est une aussi, qui n'a pas à en envoyer une seconde, et
	 * la date écarte la ligne que l'exclusion d'une réponse plus ancienne a posée (`exclude()`).
	 */
	public static function fillAnsweredByEmail(\structure\Structure $eStructureCommunity, \user\User $eUser, \Collection $cCollect): void {

		if($cCollect->empty()) {
			return;
		}

		$cCollectResponse = CollectResponse::model()
			->select([
				'collect',
				'answeredAt' => new \Sql('MAX(answeredAt)'),
			])
			->whereCollect('IN', $cCollect->getIds())
			->whereResponse('IN', new ResponseModel()
				->select('id')
				->whereCommunity($eStructureCommunity)
				->whereEmail($eUser['email'])
				->whereStatus(Response::ACTIVE)
				->getSql())
			->group('collect')
			->getCollection(index: 'collect');

		foreach($cCollect as $eCollect) {
			$eCollect['answeredByEmail'] = (
				$cCollectResponse->offsetExists($eCollect['id']) and
				$cCollectResponse[$eCollect['id']]['answeredAt'] >= $eCollect['createdAt']
			);
		}

	}

	/**
	 * Les réponses exclues de chaque collecte, indexées par collecte : la liste de leurs ids.
	 */
	public static function getExcludedByCollects(\Collection $cCollect): array {

		$collectIds = $cCollect->getIds();
		$excluded = array_fill_keys($collectIds, []);

		if($collectIds === []) {
			return $excluded;
		}

		$cCollectResponse = CollectResponse::model()
			->select(['collect', 'response'])
			->whereCollect('IN', $collectIds)
			->whereExcluded(TRUE)
			->getCollection();

		foreach($cCollectResponse as $eCollectResponse) {
			$excluded[$eCollectResponse['collect']['id']][] = $eCollectResponse['response']['id'];
		}

		return $excluded;

	}

	/**
	 * Exclut une réponse de la collecte. Une réponse qui n'y a rien envoyé reçoit une ligne, datée de
	 * sa dernière saisie, `answeredAt` ne pouvant rester vide ; une réponse exclue n'est plus
	 * comptée (`getAnswers()`), et la date ne se lit nulle part.
	 */
	public static function exclude(Collect $eCollect, Response $eResponse): void {

		$eResponse->expects(['createdAt', 'updatedAt']);

		$eCollectResponse = new CollectResponse([
			'collect' => $eCollect,
			'response' => $eResponse,
			'answeredAt' => $eResponse['updatedAt'] ?? $eResponse['createdAt'],
			'excluded' => TRUE,
		]);

		$inserted = CollectResponse::model()
			->option('add-ignore')
			->insert($eCollectResponse);

		if($inserted === 0) {

			// Un tableau de valeurs : la ligne se désigne par la clé unique, son id n'est pas lu.
			CollectResponse::model()
				->whereCollect($eCollect)
				->whereResponse($eResponse)
				->update(['excluded' => TRUE]);

		}

	}

}
?>
