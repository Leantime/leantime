<?php

/**
 * Client class - All data access for clients
 */

namespace Leantime\Domain\Clients\Repositories;

use Illuminate\Database\ConnectionInterface;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Core\Db\Db as DbCore;
use Leantime\Core\Db\Repository;

class Clients extends Repository
{
    public string $name;

    protected string $entity = 'clients';

    public int $id;

    private ConnectionInterface $db;

    private readonly DatabaseHelper $dbHelper;

    /**
     * __construct - get database connection
     */
    public function __construct(DbCore $db, DatabaseHelper $dbHelper)
    {
        $this->db = $db->getConnection();
        $this->dbHelper = $dbHelper;
    }

    /**
     * getClient - get one client from db
     */
    public function getClient(int|string $id): array|false
    {
        $result = $this->db->table('zp_clients')
            ->select(
                'zp_clients.id',
                'zp_clients.name',
                'zp_clients.street',
                'zp_clients.zip',
                'zp_clients.city',
                'zp_clients.state',
                'zp_clients.country',
                'zp_clients.phone',
                'zp_clients.internet',
                'zp_clients.email'
            )
            ->selectRaw('COUNT('.$this->dbHelper->wrapColumn('zp_projects.clientId').') AS '.$this->dbHelper->wrapColumn('numberOfProjects'))
            ->leftJoin('zp_projects', 'zp_clients.id', '=', 'zp_projects.clientId')
            ->where('zp_clients.id', $id)
            ->groupBy(
                'zp_clients.id',
                'zp_clients.name',
                'zp_clients.street',
                'zp_clients.zip',
                'zp_clients.city',
                'zp_clients.state',
                'zp_clients.country',
                'zp_clients.phone',
                'zp_clients.internet',
                'zp_clients.email'
            )
            ->orderBy('zp_clients.name')
            ->limit(1)
            ->first();

        if ($result !== null) {
            $row = (array) $result;
            $this->name = $row['name'];
            $this->id = $row['id'];

            return $row;
        }

        return false;
    }

    /**
     * getAll - get all clients
     */
    public function getAll(): array
    {
        $results = $this->db->table('zp_clients')
            ->select(
                'zp_clients.id',
                'zp_clients.name',
                'zp_clients.internet'
            )
            ->selectRaw('COUNT('.$this->dbHelper->wrapColumn('zp_projects.clientId').') AS '.$this->dbHelper->wrapColumn('numberOfProjects'))
            ->leftJoin('zp_projects', 'zp_clients.id', '=', 'zp_projects.clientId')
            ->groupBy(
                'zp_clients.id',
                'zp_clients.name',
                'zp_clients.internet'
            )
            ->orderBy('zp_clients.name')
            ->get();

        return array_map(fn ($item): array => (array) $item, $results->toArray());
    }

    /**
     * @return int|mixed
     */
    public function getNumberOfClients(): mixed
    {
        return $this->db->table('zp_clients')->count();
    }

    /**
     * Whether a client with this name exists, ignoring case and spaces around it.
     */
    public function clientNameExists(string $name): bool
    {
        return $this->db->table('zp_clients')
            ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower(trim($name))])
            ->exists();
    }

    public function isClient(array $values): bool
    {
        return $this->db->table('zp_clients')
            ->where('name', $values['name'])
            ->where('street', $values['street'])
            ->exists();
    }

    public function getClientsUsers(int|string $clientId): false|array
    {
        $results = $this->db->table('zp_user')
            ->select(
                'id',
                'firstname',
                'lastname',
                'username',
                'notifications',
                'profileId',
                'phone',
                'status'
            )
            ->where('clientId', $clientId)
            ->where(function ($query): void {
                $query->whereNull('source')
                    ->orWhere('source', '!=', 'api');
            })
            ->get();

        return array_map(fn ($item): array => (array) $item, $results->toArray());
    }

    /**
     * addClient - add a client and postback test
     */
    public function addClient(array $values): false|string
    {
        $id = $this->db->table('zp_clients')->insertGetId([
            'name' => $values['name'],
            'street' => $values['street'] ?? '',
            'zip' => $values['zip'] ?? '',
            'city' => $values['city'] ?? '',
            'state' => $values['state'] ?? '',
            'country' => $values['country'] ?? '',
            'phone' => $values['phone'] ?? '',
            'internet' => $values['internet'] ?? '',
            'email' => $values['email'] ?? '',
        ]);

        return (string) $id;
    }

    /**
     * editClient - edit a client
     */
    public function editClient(array $values, int|string $id): bool
    {
        $this->db->table('zp_clients')
            ->where('id', $id)
            ->update([
                'name' => $values['name'],
                'street' => $values['street'],
                'zip' => $values['zip'],
                'city' => $values['city'],
                'state' => $values['state'],
                'country' => $values['country'],
                'phone' => $values['phone'],
                'internet' => $values['internet'],
                'email' => $values['email'],
            ]);

        return true;
    }

    /**
     * deleteClient - delete the client row.
     *
     * Its projects are deleted beforehand by the Clients service, through the Projects service, so
     * they get the same cleanup as any other deleted project.
     */
    public function deleteClient(int|string $id): bool
    {
        return $this->db->table('zp_clients')
            ->where('id', $id)
            ->delete() > 0;
    }

    /**
     * hasTickets - check if a project has Tickets
     */
    public function hasTickets(int|string $id): bool
    {
        return $this->db->table('zp_projects')
            ->join('zp_tickets', 'zp_projects.id', '=', 'zp_tickets.projectId')
            ->where('zp_projects.clientId', $id)
            ->exists();
    }

    /**
     * The client's projects that have to-dos or milestones: the ones {@see hasTickets()} is about.
     *
     * @return array<int, array{id: int, name: string}>
     */
    public function getProjectsWithTickets(int $id): array
    {
        return $this->db->table('zp_projects')
            ->select('zp_projects.id', 'zp_projects.name')
            ->where('zp_projects.clientId', $id)
            ->whereExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('zp_tickets')
                    ->whereColumn('zp_tickets.projectId', 'zp_projects.id');
            })
            ->orderBy('zp_projects.name')
            ->get()
            ->map(fn (object $project): array => ['id' => (int) $project->id, 'name' => (string) $project->name])
            ->all();
    }
}
