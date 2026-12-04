<?php

namespace App\Service;

use App\Entity\Point;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class PointCsvImportService
{
    private const HEADER = ['nom', 'prénom', 'points', 'email', 'raison'];
    private const MAX_ROWS = 500;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserRepository $users,
        private readonly ValidatorInterface $validator,
    ) {
    }

    /** @return array{created: int, errors: list<string>} */
    public function import(UploadedFile $file, string $guildId): array
    {
        $content = file_get_contents($file->getPathname());
        if ($content === false) {
            throw new \RuntimeException('Impossible de lire le fichier CSV.');
        }
        if (!preg_match('//u', $content)) {
            return ['created' => 0, 'errors' => ['Le fichier doit être encodé en UTF-8.']];
        }
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);

        try {
            $records = $this->parse($content);
        } catch (\InvalidArgumentException $exception) {
            return ['created' => 0, 'errors' => [$exception->getMessage()]];
        }
        if ($records === [] || $records[0]['fields'] !== self::HEADER) {
            return ['created' => 0, 'errors' => ['L’en-tête doit être exactement : nom;prénom;points;email;raison.']];
        }
        array_shift($records);
        if ($records === []) {
            return ['created' => 0, 'errors' => ['Le fichier ne contient aucune ligne de données.']];
        }

        $errors = [];
        $points = [];
        $emailCache = [];
        $nameCache = [];
        foreach ($records as $record) {
            $line = $record['line'];
            $fields = $record['fields'];
            if (count($fields) !== 5) {
                $errors[] = sprintf('Ligne %d : cinq colonnes sont attendues.', $line);
                continue;
            }
            [$nom, $prenom, $value, $email, $reason] = array_map('trim', $fields);
            $number = str_replace(',', '.', $value);
            if (!preg_match('/^[+-]?(?:\d+(?:\.\d+)?|\.\d+)$/D', $number) || !is_finite((float) $number)) {
                $errors[] = sprintf('Ligne %d : nombre de points invalide.', $line);
                continue;
            }

            $matches = [];
            if ($email !== '') {
                $key = strtolower($email);
                if (!array_key_exists($key, $emailCache)) {
                    $emailCache[$key] = $this->users->createQueryBuilder('u')
                        ->where('LOWER(u.email) = :email')
                        ->setParameter('email', $key)
                        ->getQuery()->getResult();
                }
                $matches = $emailCache[$key];
            }
            if ($matches === [] && $nom !== '' && $prenom !== '') {
                $key = strtolower($nom)."\0".strtolower($prenom);
                if (!array_key_exists($key, $nameCache)) {
                    $nameCache[$key] = $this->users->createQueryBuilder('u')
                        ->where('LOWER(u.nom) = :nom')
                        ->andWhere('LOWER(u.prenom) = :prenom')
                        ->setParameter('nom', strtolower($nom))
                        ->setParameter('prenom', strtolower($prenom))
                        ->getQuery()->getResult();
                }
                $matches = $nameCache[$key];
            }
            if (count($matches) !== 1) {
                $errors[] = sprintf(
                    'Ligne %d : %s',
                    $line,
                    $matches === [] ? 'utilisateur introuvable (e-mail ou nom et prénom).' : 'plusieurs utilisateurs correspondent ; indiquez un e-mail unique.',
                );
                continue;
            }

            $point = (new Point())
                ->setUser($matches[0])
                ->setPoints((float) $number)
                ->setReason($reason === '' ? 'Aucune raison fournie' : $reason)
                ->setGuildId($guildId);
            $violations = $this->validator->validate($point);
            if (count($violations) > 0) {
                $errors[] = sprintf('Ligne %d : %s', $line, $violations[0]->getMessage());
                continue;
            }
            $points[] = $point;
        }
        if ($errors !== []) {
            return ['created' => 0, 'errors' => $errors];
        }
        foreach ($points as $point) {
            $this->em->persist($point);
        }
        $this->em->flush();

        return ['created' => count($points), 'errors' => []];
    }

    /** @return list<array{line: int, fields: list<string>}> */
    private function parse(string $content): array
    {
        $records = [];
        $fields = [];
        $field = '';
        $state = 'start';
        $line = 1;
        $startLine = 1;
        $length = strlen($content);
        for ($i = 0; $i < $length; ++$i) {
            $char = $content[$i];
            if ($state === 'quoted') {
                if ($char === '"') {
                    if ($i + 1 < $length && $content[$i + 1] === '"') {
                        $field .= '"';
                        ++$i;
                    } else {
                        $state = 'closed';
                    }
                } else {
                    if ($char === "\r") {
                        if ($i + 1 < $length && $content[$i + 1] === "\n") {
                            $field .= "\r";
                            ++$i;
                            $char = "\n";
                        }
                        ++$line;
                    } elseif ($char === "\n") {
                        ++$line;
                    }
                    $field .= $char;
                }
                continue;
            }
            if ($char === ';' || $char === "\r" || $char === "\n") {
                $fields[] = $field;
                $field = '';
                $state = 'start';
                if ($char !== ';') {
                    if ($char === "\r" && $i + 1 < $length && $content[$i + 1] === "\n") {
                        ++$i;
                    }
                    if ($fields !== ['']) {
                        $records[] = ['line' => $startLine, 'fields' => $fields];
                    }
                    $fields = [];
                    $startLine = ++$line;
                }
            } elseif ($char === '"' && $state === 'start') {
                $state = 'quoted';
            } elseif ($char === '"' || $state === 'closed') {
                throw new \InvalidArgumentException(sprintf('Ligne %d : format CSV invalide.', $startLine));
            } else {
                $state = 'unquoted';
                $field .= $char;
            }
            if (count($records) > self::MAX_ROWS + 1) {
                throw new \InvalidArgumentException(sprintf('Le fichier ne peut pas contenir plus de %d lignes de données.', self::MAX_ROWS));
            }
        }
        if ($state === 'quoted') {
            throw new \InvalidArgumentException(sprintf('Ligne %d : guillemet non fermé.', $startLine));
        }
        if ($fields !== [] || $field !== '' || $state === 'closed') {
            $fields[] = $field;
            $records[] = ['line' => $startLine, 'fields' => $fields];
        }
        if (count($records) > self::MAX_ROWS + 1) {
            throw new \InvalidArgumentException(sprintf('Le fichier ne peut pas contenir plus de %d lignes de données.', self::MAX_ROWS));
        }

        return $records;
    }
}
