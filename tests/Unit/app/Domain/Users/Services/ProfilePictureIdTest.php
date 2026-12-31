<?php

namespace Unit\app\Domain\Users\Services;

use Leantime\Core\Support\Avatarcreator;
use Leantime\Domain\Users\Repositories\Users as UserRepository;
use Leantime\Domain\Users\Services\Users;
use PHPUnit\Framework\Attributes\DataProvider;
use SVG\SVG;
use Unit\TestCase;

/**
 * The image route is also called without a user ("false" or empty). Those values get the
 * placeholder picture and never reach the query: its id column only takes numbers on PostgreSQL.
 */
final class ProfilePictureIdTest extends TestCase
{
    private function service(UserRepository $repository, Avatarcreator $avatars): Users
    {
        $service = (new \ReflectionClass(Users::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Users::class, 'userRepo'))->setValue($service, $repository);
        (new \ReflectionProperty(Users::class, 'avatarcreator'))->setValue($service, $avatars);

        return $service;
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function valuesThatAreNotIds(): array
    {
        return ['the word false' => ['false'], 'empty' => [''], 'false' => [false], 'null' => [null], 'text' => ['12abc'], 'too large' => ['99999999999999999999'], 'a list' => [['1']]];
    }

    /**
     * @dataProvider valuesThatAreNotIds
     */
    #[DataProvider('valuesThatAreNotIds')]
    public function test_a_value_that_is_not_an_id_gets_the_placeholder(mixed $id): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->expects($this->never())->method('getProfilePicture');
        $avatars = $this->createMock(Avatarcreator::class);
        $avatars->expects($this->once())->method('getAvatar')->with('👻')->willReturn(new SVG(1, 1));

        $this->service($repository, $avatars)->getProfilePicture($id);
    }

    public function test_an_id_from_the_address_is_looked_up_as_a_number(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->expects($this->once())->method('getProfilePicture')->with(7)->willReturn(['profileId' => null, 'firstname' => 'Ada', 'lastname' => 'Byron']);
        $avatars = $this->createMock(Avatarcreator::class);
        $avatars->expects($this->once())->method('getAvatar')->with('Ada Byron')->willReturn(new SVG(1, 1));

        $this->service($repository, $avatars)->getProfilePicture('7');
    }
}
