<?php
namespace learning;

/**
 * Les questions du réseau qu'une formation ne pose pas. Elles s'écrivent toutes ensemble, depuis le
 * panneau des paramètres de la formation (`synchronizeByCourse()`).
 */
class EnrollmentQuestionExclusionLib extends EnrollmentQuestionExclusionCrud {

	/**
	 * Les ids des questions qu'une formation écarte.
	 */
	public static function getQuestionsByCourse(Course $eCourse): array {

		return EnrollmentQuestionExclusion::model()
			->whereCourse($eCourse)
			->getColumn('question')
			->getIds();

	}

	/**
	 * Aligne les exclusions d'une formation dans un usage sur les questions du réseau que le formulaire
	 * montrait (`$questionsShown`) et sur celles qu'il a laissées cochées (`$questionsPosed`). Une question
	 * qui n'y était pas garde son état : le réseau l'a ajoutée depuis l'ouverture du formulaire, ou l'a
	 * supprimée. Seules les questions actives du réseau de la formation dans cet usage sont concernées : un
	 * id d'une autre portée, posté à la main, est ignoré.
	 */
	public static function synchronizeByCourse(Course $eCourse, string $kind, array $questionsShown, array $questionsPosed): void {

		$eCourse->expects(['community']);

		$questionsNetwork = array_intersect(EnrollmentQuestionLib::getByCommunity($eCourse['community'], $kind)->getIds(), $questionsShown);

		if($questionsNetwork === []) {
			return;
		}

		$questionsExcluded = array_values(array_diff($questionsNetwork, $questionsPosed));

		EnrollmentQuestionExclusion::model()->beginTransaction();

			$cEnrollmentQuestionExclusion = EnrollmentQuestionExclusion::model()
				->select(['id', 'question'])
				->whereCourse($eCourse)
				->whereQuestion('IN', $questionsNetwork)
				->getCollection();

			foreach($cEnrollmentQuestionExclusion as $eEnrollmentQuestionExclusion) {

				$question = $eEnrollmentQuestionExclusion['question']['id'];

				if(in_array($question, $questionsExcluded)) {
					array_delete($questionsExcluded, $question);
				} else {
					self::delete($eEnrollmentQuestionExclusion);
				}

			}

			foreach($questionsExcluded as $question) {

				self::create(new EnrollmentQuestionExclusion([
					'question' => new EnrollmentQuestion(['id' => $question]),
					'course' => $eCourse,
				]));

			}

		EnrollmentQuestionExclusion::model()->commit();

	}

	public static function deleteByCourse(Course $eCourse): void {

		$cEnrollmentQuestionExclusion = EnrollmentQuestionExclusion::model()
			->select('id')
			->whereCourse($eCourse)
			->getCollection();

		foreach($cEnrollmentQuestionExclusion as $eEnrollmentQuestionExclusion) {
			self::delete($eEnrollmentQuestionExclusion);
		}

	}

}
?>
