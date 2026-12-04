<?php

namespace App\Controller\Admin;

use App\Entity\GuildInformation;
use App\Entity\Date;
use App\Entity\Point;
use App\Entity\User;
use App\Form\AddAdminType;
use App\Form\AddAPIUserType;
use App\Service\PointCsvImportService;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminDashboard;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Dashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\MenuItem;
use EasyCorp\Bundle\EasyAdminBundle\Config\UserMenu;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractDashboardController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Security\Core\User\UserInterface;

#[AdminDashboard(routePath: '/admin', routeName: 'admin')]
class DashboardController extends AbstractDashboardController
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public function index(): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $ids = array_values(array_unique($user->getGuildIds()));
        $guilds = [];
        $recentPoints = [];
        $upcomingDates = [];
        $em = $this->entityManager;

        if ($ids !== []) {
            $names = [];
            foreach ($em->getRepository(GuildInformation::class)->findBy(['guild_id' => $ids]) as $guild) {
                $names[$guild->getGuildId()] = $guild->getName();
            }

            $totals = $em->getRepository(Point::class)->createQueryBuilder('p')
                ->select('p.guild_id AS guildId, COUNT(p.id) AS assignments, COUNT(DISTINCT u.id) AS recipients, SUM(p.points) AS points')
                ->join('p.user', 'u')
                ->where('p.guild_id IN (:guilds)')
                ->setParameter('guilds', $ids)
                ->groupBy('p.guild_id')
                ->getQuery()->getArrayResult();
            $totalsByGuild = [];
            foreach ($totals as $total) {
                $totalsByGuild[$total['guildId']] = $total;
            }
            foreach ($ids as $id) {
                $guilds[$id] = [
                    'name' => $names[$id] ?? 'Guilde inconnue',
                    'assignments' => (int) ($totalsByGuild[$id]['assignments'] ?? 0),
                    'recipients' => (int) ($totalsByGuild[$id]['recipients'] ?? 0),
                    'points' => (float) ($totalsByGuild[$id]['points'] ?? 0),
                ];
            }

            $recentPoints = $em->getRepository(Point::class)->createQueryBuilder('p')
                ->addSelect('u')
                ->join('p.user', 'u')
                ->where('p.guild_id IN (:guilds)')
                ->setParameter('guilds', $ids)
                ->orderBy('p.date', 'DESC')
                ->addOrderBy('p.id', 'DESC')
                ->setMaxResults(10)
                ->getQuery()->getResult();

            $upcomingDates = $em->getRepository(Date::class)->createQueryBuilder('d')
                ->where('d.guild_id IN (:guilds)')
                ->andWhere('d.dateDebut >= :now')
                ->setParameter('guilds', $ids)
                ->setParameter('now', new \DateTime())
                ->orderBy('d.dateDebut', 'ASC')
                ->addOrderBy('d.id', 'ASC')
                ->setMaxResults(5)
                ->getQuery()->getResult();
        }

        return $this->render('admin/dashboard.html.twig', [
            'guilds' => $guilds,
            'recent_points' => $recentPoints,
            'upcoming_dates' => $upcomingDates,
        ]);
    }

    public function configureDashboard(): Dashboard
    {
        return Dashboard::new()
            ->setTitle('Cg Site')
            ->setFaviconPath('logo.png');
    }

    public function configureUserMenu(UserInterface $user): UserMenu
    {
        $url = $this->generateUrl('app_home');
        return parent::configureUserMenu($user)
            ->setName($user)
            ->setAvatarUrl($user->getAvatar())
            ->addMenuItems([
                MenuItem::linkToUrl('Retour à la page d\'accueil', 'fa fa-home', $url),
            ]);
    }

    public function configureMenuItems(): iterable
    {
        yield MenuItem::linkToDashboard('Dashboard', 'fa fa-home');
        yield MenuItem::linkTo(DateCrudController::class, 'Dates des sessions', 'fas fa-calendar')->setPermission('ROLE_ADMIN');
        yield MenuItem::linkTo(PointCrudController::class, 'Points des utilisateurs', 'fas fa-list')->setPermission('ROLE_ADMIN');
        yield MenuItem::linkTo(PointCrudV2Controller::class, 'Points des utilisateurs (V2)', 'fas fa-list')
            ->setPermission('ROLE_GUILD_HANDLER');
        yield MenuItem::linkToRoute('Importer des points CSV', 'fas fa-file-csv', 'admin_points_import')->setPermission('ROLE_GUILD_HANDLER');
        yield MenuItem::linkTo(UserCrudController::class, 'Utilisateurs', 'fas fa-users')->setPermission('ROLE_ADMIN');
        yield MenuItem::linkToRoute('Ajouter un utilisateur comme administrateur', 'fas fa-user-plus', 'add_admin_user')->setPermission('ROLE_SUPER_ADMIN');
        yield MenuItem::linkToRoute('Ajouter un utilisateur comme utilisateur API', 'fas fa-user-plus', 'add_api_user')->setPermission('ROLE_SUPER_ADMIN');
        yield MenuItem::linkTo(EventCrudController::class, 'Événements', 'fas fa-bars')->setPermission('ROLE_ADMIN');
    }

    #[IsGranted('ROLE_GUILD_HANDLER')]
    #[AdminRoute(path: '/points/import', name: 'points_import', options: ['methods' => ['GET', 'POST']])]
    public function importPoints(Request $request, EntityManagerInterface $em, PointCsvImportService $importer): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $ids = array_values(array_unique($user->getGuildIds()));
        $guilds = $ids === [] ? [] : $em->getRepository(GuildInformation::class)->findBy(['guild_id' => $ids]);
        $names = [];
        foreach ($guilds as $guild) {
            $names[$guild->getGuildId()] = $guild->getName();
        }
        $choices = [];
        foreach ($ids as $id) {
            $choices[($names[$id] ?? 'Guilde inconnue').' ('.$id.')'] = $id;
        }

        $builder = $this->createFormBuilder()
            ->add('file', FileType::class, [
                'label' => 'Fichier CSV',
                'attr' => ['accept' => '.csv,text/csv', 'class' => 'form-control mb-3'],
                'constraints' => [
                    new Assert\NotNull(message: 'Veuillez choisir un fichier CSV.'),
                    new Assert\File(
                        maxSize: '1M',
                        mimeTypes: ['text/plain', 'text/csv', 'application/csv', 'text/x-csv', 'text/x-comma-separated-values', 'application/vnd.ms-excel'],
                        maxSizeMessage: 'Le fichier CSV ne doit pas dépasser 1 Mo.',
                        mimeTypesMessage: 'Veuillez choisir un fichier CSV valide.',
                        extensionsMessage: 'Veuillez choisir un fichier CSV valide.',
                    ),
                ],
            ]);
        if (count($ids) > 1) {
            $builder->add('guild', ChoiceType::class, [
                'label' => 'Guilde',
                'choices' => $choices,
                'attr' => ['class' => 'form-select mb-3'],
                'placeholder' => 'Sélectionnez une guilde',
                'invalid_message' => 'La guilde sélectionnée n’est pas autorisée.',
                'constraints' => [new Assert\NotBlank(message: 'Veuillez choisir une guilde.')],
            ]);
        }
        $form = $builder->add('submit', SubmitType::class, ['label' => 'Importer', 'attr' => ['class' => 'btn btn-primary mt-3']])->getForm();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if ($ids === []) {
                $form->addError(new FormError('Vous ne gérez aucune guilde. L’import est impossible.'));
            } else {
                $data = $form->getData();
                $guildId = count($ids) === 1 ? $ids[0] : $data['guild'];
                $result = $importer->import($data['file'], $guildId);
                foreach ($result['errors'] as $error) {
                    $form->addError(new FormError($error));
                }
                if ($result['errors'] === []) {
                    $this->addFlash('success', sprintf('%d attribution(s) de points importée(s).', $result['created']));
                    return $this->redirectToRoute('admin_points_import');
                }
            }
        }

        return $this->render('admin/import_points.html.twig', [
            'form' => $form->createView(),
            'guild_name' => count($ids) === 1 ? ($names[$ids[0]] ?? $ids[0]) : null,
            'no_guild' => $ids === [],
        ]);
    }

    #[IsGranted('ROLE_GUILD_HANDLER')]
    #[AdminRoute(path: '/points/import/template', name: 'points_import_template', options: ['methods' => ['GET']])]
    public function importPointsTemplate(): Response
    {
        return new Response("nom;prénom;points;email;raison\r\n", 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="modele-import-points.csv"',
        ]);
    }


    #[IsGranted('ROLE_SUPER_ADMIN')]
    #[Route('/add/admin', name: 'add_admin_user')]
    public function dashboardUsers(Request $request, EntityManagerInterface $em): Response
    {
        $form = $this->createForm(AddAdminType::class);

        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            /** @var User $user */
            $user = $data['user'];
            $user->addRole('ROLE_GUILD_HANDLER');
            /** @var GuildInformation $guild */
            foreach ($data['guilds'] as $guild) {
                $user->setGuildIds([...$user->getGuildIds(), $guild->getGuildId()]);
            }
            $em->flush();
            $this->addFlash('success', 'Enregistrement réussi !');
        }
        return $this->render('admin/addadmin.html.twig', [
            'form' => $form->createView(),
        ]);
    }

    #[IsGranted('ROLE_SUPER_ADMIN')]
    #[Route('/add/api_user', name: 'add_api_user')]
    public function dashboardApiUsers(Request $request, EntityManagerInterface $em, UserPasswordHasherInterface $hasher): Response
    {
        $form = $this->createForm(AddAPIUserType::class);

        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            /** @var User $user */
            $user = $data['user'];
            $password = $data['password'];
            $password = $hasher->hashPassword($user, $password);
            $user->setPassword($password);
            $user->addRole('ROLE_GUILD_HANDLER');
            /** @var GuildInformation $guild */
            foreach ($data['guilds'] as $guild) {
                $user->setGuildIds([...$user->getGuildIds(), $guild->getGuildId()]);
            }
            $em->flush();
            $this->addFlash('success', 'Enregistrement réussi !');
        }
        return $this->render('admin/addapiuser.html.twig', [
            'form' => $form->createView(),
        ]);
    }
}
