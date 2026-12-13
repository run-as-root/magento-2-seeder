<?php

declare(strict_types=1);

namespace RunAsRoot\Seeder\Test\Unit\Service;

use RunAsRoot\Seeder\Service\ReviewCreator;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Review\Model\Rating;
use Magento\Review\Model\RatingFactory;
use Magento\Review\Model\ResourceModel\Rating\Collection as RatingCollection;
use Magento\Review\Model\Review;
use Magento\Review\Model\ReviewFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ReviewCreatorTest extends TestCase
{
    /** ProductReview declares Magento's magic setters so PHPUnit can double them. */
    private function buildReviewMock(): Review&MockObject
    {
        return $this->getMockBuilder(ProductReview::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'save', 'getId', 'getEntityIdByCode', 'setEntityId',
                'setEntityPkValue', 'setStatusId', 'setTitle', 'setDetail', 'setNickname', 'setStoreId', 'setStores',
            ])
            ->getMock();
    }

    public function test_create_saves_review_with_spec_fields(): void
    {
        $review = $this->buildReviewMock();
        $review->method('getEntityIdByCode')->willReturn(1);
        $review->expects($this->once())->method('setEntityId')->with(1)->willReturnSelf();
        $review->expects($this->once())->method('setEntityPkValue')->with(42)->willReturnSelf();
        $review->expects($this->once())->method('setStatusId')->with(Review::STATUS_APPROVED)->willReturnSelf();
        $review->expects($this->once())->method('setTitle')->with('Great product')->willReturnSelf();
        $review->expects($this->once())->method('setDetail')->with('Truly loved it')->willReturnSelf();
        $review->expects($this->once())->method('setNickname')->with('happycat')->willReturnSelf();
        $review->expects($this->once())->method('setStoreId')->with(1)->willReturnSelf();
        $review->expects($this->once())->method('setStores')->with([0, 1])->willReturnSelf();
        $review->expects($this->once())->method('save')->willReturnSelf();
        $review->method('getId')->willReturn(99);

        $reviewFactory = $this->createMock(ReviewFactory::class);
        $reviewFactory->method('create')->willReturn($review);

        $ratingFactory = $this->createMock(RatingFactory::class);
        $ratingFactory->method('create')->willReturn($this->buildRatingWithNoOptions());

        $logger = $this->createMock(LoggerInterface::class);

        $creator = new ReviewCreator($reviewFactory, $ratingFactory, $logger, $this->createMock(ResourceConnection::class));
        $creator->create(42, [
            'nickname' => 'happycat',
            'title'    => 'Great product',
            'detail'   => 'Truly loved it',
            'rating'   => 3,
        ]);
    }

    public function test_create_uses_product_entity_code_for_entity_id(): void
    {
        $review = $this->buildReviewMock();
        $review->expects($this->once())
            ->method('getEntityIdByCode')
            ->with(Review::ENTITY_PRODUCT_CODE)
            ->willReturn(7);
        $review->expects($this->once())->method('setEntityId')->with(7)->willReturnSelf();
        $review->method('setEntityPkValue')->willReturnSelf();
        $review->method('setStatusId')->willReturnSelf();
        $review->method('setTitle')->willReturnSelf();
        $review->method('setDetail')->willReturnSelf();
        $review->method('setNickname')->willReturnSelf();
        $review->method('setStoreId')->willReturnSelf();
        $review->method('setStores')->willReturnSelf();
        $review->method('save')->willReturnSelf();
        $review->method('getId')->willReturn(1);

        $reviewFactory = $this->createMock(ReviewFactory::class);
        $reviewFactory->method('create')->willReturn($review);

        $ratingFactory = $this->createMock(RatingFactory::class);
        $ratingFactory->method('create')->willReturn($this->buildRatingWithNoOptions());

        $logger = $this->createMock(LoggerInterface::class);

        $creator = new ReviewCreator($reviewFactory, $ratingFactory, $logger, $this->createMock(ResourceConnection::class));
        $creator->create(1, [
            'nickname' => 'n',
            'title'    => 't',
            'detail'   => 'd',
            'rating'   => 3,
        ]);
    }

    public function test_create_applies_rating_option_vote(): void
    {
        $review = $this->buildPermissiveReview(777);

        $reviewFactory = $this->createMock(ReviewFactory::class);
        $reviewFactory->method('create')->willReturn($review);

        // Build five option mocks with distinct ids; rating=4 should pick index 3 (id=40).
        $options = [];
        foreach ([10, 20, 30, 40, 50] as $optId) {
            $option = new class($optId) {
                public function __construct(private int $optId) {}
                public function getId(): int { return $this->optId; }
            };
            $options[] = $option;
        }

        $ratingObj = $this->buildRatingMock();
        $ratingObj->setData('options', $options);
        $ratingObj->expects($this->once())
            ->method('setReviewId')
            ->with(777)
            ->willReturnSelf();
        $ratingObj->expects($this->once())
            ->method('addOptionVote')
            ->with(40, 123)
            ->willReturnSelf();

        $rating = $this->buildRatingMock();
        $rating->method('getResourceCollection')->willReturn($this->buildRatingCollectionMock([$ratingObj]));

        $ratingFactory = $this->createMock(RatingFactory::class);
        $ratingFactory->method('create')->willReturn($rating);

        $logger = $this->createMock(LoggerInterface::class);

        $creator = new ReviewCreator($reviewFactory, $ratingFactory, $logger, $this->createMock(ResourceConnection::class));
        $creator->create(123, [
            'nickname' => 'n',
            'title'    => 't',
            'detail'   => 'd',
            'rating'   => 4,
        ]);
    }

    public function test_create_with_invalid_rating_skips_rating_step(): void
    {
        $review = $this->buildPermissiveReview(1);

        $reviewFactory = $this->createMock(ReviewFactory::class);
        $reviewFactory->method('create')->willReturn($review);

        $ratingFactory = $this->createMock(RatingFactory::class);
        // Rating factory must NOT be called for invalid rating.
        $ratingFactory->expects($this->never())->method('create');

        $logger = $this->createMock(LoggerInterface::class);

        $creator = new ReviewCreator($reviewFactory, $ratingFactory, $logger, $this->createMock(ResourceConnection::class));
        $creator->create(1, [
            'nickname' => 'n',
            'title'    => 't',
            'detail'   => 'd',
            'rating'   => 0,
        ]);

        $creator->create(1, [
            'nickname' => 'n',
            'title'    => 't',
            'detail'   => 'd',
            'rating'   => 99,
        ]);
    }

    public function test_create_with_default_store_id_uses_1(): void
    {
        $review = $this->buildReviewMock();
        $review->method('getEntityIdByCode')->willReturn(1);
        $review->method('setEntityId')->willReturnSelf();
        $review->method('setEntityPkValue')->willReturnSelf();
        $review->method('setStatusId')->willReturnSelf();
        $review->method('setTitle')->willReturnSelf();
        $review->method('setDetail')->willReturnSelf();
        $review->method('setNickname')->willReturnSelf();
        $review->expects($this->once())->method('setStoreId')->with(1)->willReturnSelf();
        $review->expects($this->once())->method('setStores')->with([0, 1])->willReturnSelf();
        $review->method('save')->willReturnSelf();
        $review->method('getId')->willReturn(1);

        $reviewFactory = $this->createMock(ReviewFactory::class);
        $reviewFactory->method('create')->willReturn($review);

        $ratingFactory = $this->createMock(RatingFactory::class);
        $ratingFactory->method('create')->willReturn($this->buildRatingWithNoOptions());

        $logger = $this->createMock(LoggerInterface::class);

        $creator = new ReviewCreator($reviewFactory, $ratingFactory, $logger, $this->createMock(ResourceConnection::class));
        $creator->create(1, [
            'nickname' => 'n',
            'title'    => 't',
            'detail'   => 'd',
            'rating'   => 3,
            // no store_id
        ]);
    }

    public function test_create_swallows_exception_as_warning(): void
    {
        $review = $this->buildReviewMock();
        $review->method('getEntityIdByCode')->willReturn(1);
        $review->method('setEntityId')->willReturnSelf();
        $review->method('setEntityPkValue')->willReturnSelf();
        $review->method('setStatusId')->willReturnSelf();
        $review->method('setTitle')->willReturnSelf();
        $review->method('setDetail')->willReturnSelf();
        $review->method('setNickname')->willReturnSelf();
        $review->method('setStoreId')->willReturnSelf();
        $review->method('setStores')->willReturnSelf();
        $review->method('save')->willThrowException(new \RuntimeException('db down'));

        $reviewFactory = $this->createMock(ReviewFactory::class);
        $reviewFactory->method('create')->willReturn($review);

        $ratingFactory = $this->createMock(RatingFactory::class);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');

        $creator = new ReviewCreator($reviewFactory, $ratingFactory, $logger, $this->createMock(ResourceConnection::class));

        // Must not re-throw.
        $creator->create(1, [
            'nickname' => 'n',
            'title'    => 't',
            'detail'   => 'd',
            'rating'   => 3,
        ]);
    }

    public function test_create_applies_vote_to_every_rating_in_collection(): void
    {
        $review = $this->buildPermissiveReview(555);

        $reviewFactory = $this->createMock(ReviewFactory::class);
        $reviewFactory->method('create')->willReturn($review);

        $buildRatingObj = function (int $optId): Rating {
            $option = new class($optId) {
                public function __construct(private int $optId) {}
                public function getId(): int { return $this->optId; }
            };
            $ratingObj = $this->buildRatingMock();
            $ratingObj->setData('options', [$option, $option, $option, $option, $option]);
            $ratingObj->expects($this->once())->method('setReviewId')->with(555)->willReturnSelf();
            $ratingObj->expects($this->once())->method('addOptionVote')->with($optId, 321)->willReturnSelf();

            return $ratingObj;
        };

        $price = $buildRatingObj(100);
        $value = $buildRatingObj(200);
        $quality = $buildRatingObj(300);

        $rating = $this->buildRatingMock();
        $rating->method('getResourceCollection')
            ->willReturn($this->buildRatingCollectionMock([$price, $value, $quality]));

        $ratingFactory = $this->createMock(RatingFactory::class);
        $ratingFactory->method('create')->willReturn($rating);

        $creator = new ReviewCreator(
            $reviewFactory,
            $ratingFactory,
            $this->createMock(LoggerInterface::class),
            $this->createMock(ResourceConnection::class),
        );

        $creator->create(321, [
            'nickname' => 'n',
            'title'    => 't',
            'detail'   => 'd',
            'rating'   => 3,
        ]);
    }

    public function test_create_continues_when_one_rating_throws(): void
    {
        $review = $this->buildPermissiveReview(555);

        $reviewFactory = $this->createMock(ReviewFactory::class);
        $reviewFactory->method('create')->willReturn($review);

        $option = new class() {
            public function getId(): int { return 11; }
        };

        // First rating throws on addOptionVote, second must still be invoked.
        $broken = $this->buildRatingMock();
        $broken->setData('options', [$option, $option, $option, $option, $option]);
        $broken->method('setReviewId')->willReturnSelf();
        $broken->method('addOptionVote')->willThrowException(new \RuntimeException('boom'));

        $working = $this->buildRatingMock();
        $working->setData('options', [$option, $option, $option, $option, $option]);
        $working->expects($this->once())->method('setReviewId')->with(555)->willReturnSelf();
        $working->expects($this->once())->method('addOptionVote')->willReturnSelf();

        $rating = $this->buildRatingMock();
        $rating->method('getResourceCollection')->willReturn($this->buildRatingCollectionMock([$broken, $working]));

        $ratingFactory = $this->createMock(RatingFactory::class);
        $ratingFactory->method('create')->willReturn($rating);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->atLeastOnce())->method('warning');

        $creator = new ReviewCreator(
            $reviewFactory,
            $ratingFactory,
            $logger,
            $this->createMock(ResourceConnection::class),
        );

        $creator->create(321, [
            'nickname' => 'n',
            'title'    => 't',
            'detail'   => 'd',
            'rating'   => 3,
        ]);
    }

    public function test_clean_seed_reviews_deletes_reviews_for_seed_products(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('join')->willReturnSelf();
        $select->method('where')->willReturnSelf();

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        // First fetchOne: entity id for product review; fetchCol: review ids
        $connection->method('fetchOne')->willReturn(1);
        $connection->method('fetchCol')->willReturn([5, 7, 9]);
        $connection->expects($this->once())
            ->method('delete')
            ->with('review', ['review_id IN (?)' => [5, 7, 9]])
            ->willReturn(3);

        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $creator = new ReviewCreator(
            $this->createMock(ReviewFactory::class),
            $this->createMock(RatingFactory::class),
            $this->createMock(LoggerInterface::class),
            $resource,
        );

        $creator->cleanSeedReviews();
    }

    public function test_clean_seed_reviews_is_noop_when_no_matching_reviews(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('join')->willReturnSelf();
        $select->method('where')->willReturnSelf();

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchOne')->willReturn(1);
        $connection->method('fetchCol')->willReturn([]);
        $connection->expects($this->never())->method('delete');

        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $creator = new ReviewCreator(
            $this->createMock(ReviewFactory::class),
            $this->createMock(RatingFactory::class),
            $this->createMock(LoggerInterface::class),
            $resource,
        );

        $creator->cleanSeedReviews();
    }

    public function test_clean_seed_reviews_swallows_exceptions_as_warning(): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willThrowException(new \RuntimeException('db down'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');

        $creator = new ReviewCreator(
            $this->createMock(ReviewFactory::class),
            $this->createMock(RatingFactory::class),
            $logger,
            $resource,
        );

        // Must not re-throw.
        $creator->cleanSeedReviews();
    }

    private function buildPermissiveReview(int $reviewId): Review
    {
        $review = $this->buildReviewMock();
        $review->method('getEntityIdByCode')->willReturn(1);
        $review->method('setEntityId')->willReturnSelf();
        $review->method('setEntityPkValue')->willReturnSelf();
        $review->method('setStatusId')->willReturnSelf();
        $review->method('setTitle')->willReturnSelf();
        $review->method('setDetail')->willReturnSelf();
        $review->method('setNickname')->willReturnSelf();
        $review->method('setStoreId')->willReturnSelf();
        $review->method('setStores')->willReturnSelf();
        $review->method('save')->willReturnSelf();
        $review->method('getId')->willReturn($reviewId);

        return $review;
    }

    private function buildRatingWithNoOptions(): Rating
    {
        $rating = $this->buildRatingMock();
        $rating->method('getResourceCollection')->willReturn($this->buildRatingCollectionMock([]));

        return $rating;
    }

    /**
     * setReviewId is handled by DataObject::__call in real Magento, so the test double declares it.
     */
    private function buildRatingMock(): Rating&MockObject
    {
        return $this->getMockBuilder(ReviewRating::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'getResourceCollection', 'addOptionVote',
                'setReviewId',
            ])
            ->getMock();
    }

    /**
     * Rating::getResourceCollection() returns the rating resource collection, not another Rating:
     * its load() takes no required arguments (Rating::load() needs $modelId) and it is iterated
     * through getIterator().
     *
     * @param Rating[] $ratings
     */
    private function buildRatingCollectionMock(array $ratings): RatingCollection&MockObject
    {
        $collection = $this->getMockBuilder(RatingCollection::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['addEntityFilter', 'setPositionOrder', 'load', 'getIterator'])
            ->getMock();
        $collection->method('addEntityFilter')->with('product')->willReturnSelf();
        $collection->method('setPositionOrder')->willReturnSelf();
        $collection->method('load')->willReturnSelf();
        $collection->method('getIterator')->willReturn(new \ArrayIterator($ratings));

        return $collection;
    }
}

abstract class ProductReview extends Review
{
    abstract public function setEntityPkValue($value);
    abstract public function setStatusId($value);
    abstract public function setTitle($value);
    abstract public function setDetail($value);
    abstract public function setNickname($value);
    abstract public function setStoreId($value);
    abstract public function setStores($value);
}

abstract class ReviewRating extends Rating
{
    abstract public function setReviewId($value);
}
