<?php declare(strict_types=1);

namespace App\Controller;

use App\Criticalmass\Timeline\TimelineInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class TimelineController extends AbstractController
{
    /** Die Timeline beginnt im Januar 2010; frueher gibt es nichts zu zeigen. */
    private const string FIRST_MONTH = '2010-01-01';

    #[Route(
        '/timeline/{year}/{month}',
        name: 'caldera_criticalmass_timeline_yearmonth',
        requirements: ['year' => '20[0-9]{2}', 'month' => '0[1-9]|1[0-2]'],
        priority: 130
    )]
    public function yearmonthAction(TimelineInterface $cachedTimeline, int $year, int $month): Response
    {
        // Jeder Monat ist ein eigener Cache-Eintrag samt Abfragen und
        // Feeds-Aufruf. Frueher nahm die Route jedes Jahr von 0000 bis 9999 an,
        // und Monate 13–99 endeten in einem 500er (Fund G13). Jetzt gibt es
        // nur noch die Monate von Januar 2010 bis zum laufenden.
        $lowerLimitDateTime = new \DateTime(self::FIRST_MONTH);
        $currentMonth = new \DateTime((new \DateTime('@' . time()))->format('Y-m-01'));

        $startDateTime = new \DateTime(sprintf('%04d-%02d-01', $year, $month));

        if ($startDateTime < $lowerLimitDateTime || $startDateTime > $currentMonth) {
            return $this->redirectToRoute('caldera_criticalmass_timeline_index');
        }

        $endDateTime = new \DateTime(sprintf('%04d-%02d-%s', $year, $month, $startDateTime->format('t')));

        $timelineContentList = $cachedTimeline
            ->setDateRange($startDateTime, $endDateTime)
            ->execute()
            ->getTimelineContentList();

        $nextDateTime = $this->getNextDateTime($startDateTime);
        $previousDateTime = $this->getPreviousDateTime($startDateTime);

        if ($nextDateTime > $currentMonth) {
            $nextDateTime = null;
        }

        if ($previousDateTime < $lowerLimitDateTime) {
            $previousDateTime = null;
        }

        return $this->render('Timeline/yearmonth.html.twig', [
            'timelineContentList' => $timelineContentList,
            'startDateTime' => $startDateTime,
            'endDateTime' => $endDateTime,
            'nextDateTime' => $nextDateTime,
            'previousDateTime' => $previousDateTime,
        ]);
    }

    protected function getNextDateTime(\DateTime $dateTime): \DateTime
    {
        $nextDateTime = clone $dateTime;
        $dateInterval = new \DateInterval('P1M');
        return $nextDateTime->add($dateInterval);
    }

    protected function getPreviousDateTime(\DateTime $dateTime): \DateTime
    {
        $previousDateTime = clone $dateTime;
        $dateInterval = new \DateInterval('P1M');
        return $previousDateTime->sub($dateInterval);
    }

    #[Route(
        '/timeline',
        name: 'caldera_criticalmass_timeline_index',
        priority: 130
    )]
    public function indexAction(): RedirectResponse
    {
        $dateTime = new \DateTime('@' . time());

        return $this->redirectToRoute('caldera_criticalmass_timeline_yearmonth', [
            'year' => $dateTime->format('Y'),
            'month' => $dateTime->format('m'),
        ]);
    }
}
