<?php

declare(strict_types=1);

namespace Mercurius\Peer\Test;

use Mercurius\Peer\A2a;
use Mercurius\Peer\Models\ModelCallError;
use Mercurius\Peer\Models\ModelId;
use Mercurius\Peer\Models\PeerModel;
use Mercurius\Peer\Models\PeerModelList;
use PHPUnit\Framework\TestCase;

final class ModelsTest extends TestCase {
    /** @return array<string, mixed> */
    private static function model(string $id, string $kind = 'chat'): array {
        return ['id' => $id, 'kind' => $kind, 'title' => 'Opus', 'input' => ['text', 'image'], 'context' => 200_000,
            'maxOutput' => 32_000, 'tools' => true, 'efforts' => ['low', 'high'], 'price' => ['mtok_in' => 5.0, 'mtok_out' => 25.0],
            'paid' => 'key'];
    }

    public function testModelIdRejectsSeparators(): void {
        self::assertTrue(ModelId::valid('claude:claude-opus-5'));
        self::assertTrue(ModelId::valid('peer-east:openrouter:author/slug:free'));
        self::assertTrue(ModelId::valid('opus'));
        foreach (['a,b', 'a b', "a\nb", '', str_repeat('a', 201), "op\u{200B}us"] as $bad) {
            self::assertFalse(ModelId::valid($bad), $bad);
        }
    }

    public function testAliasHasNoColon(): void {
        self::assertTrue(ModelId::alias('opus'));
        self::assertTrue(ModelId::alias('my.opus-5_2'));
        self::assertFalse(ModelId::alias('a:b'));
        self::assertFalse(ModelId::alias('Opus'));
        self::assertFalse(ModelId::alias(str_repeat('a', 65)));
    }

    public function testListDropsBadModels(): void {
        $good = self::model('claude:opus');
        $good['title'] = "Op\u{200B}us\x07";
        $good['context'] = 20_000_000;
        $good['paid'] = 'gift';
        $good['price'] = ['mtok_in' => -1, 'mtok_out' => 1e9, 'call' => 0.04];
        $list = PeerModelList::parse(['models' => [$good, self::model('robot:x', 'robot'), self::model('a,b')]]);
        self::assertCount(1, $list->models);
        $model = $list->models[0];
        self::assertSame('claude:opus', $model->id);
        self::assertSame('Opus', $model->title);
        self::assertNull($model->context);
        self::assertSame('key', $model->paid);
        self::assertSame(['call' => 0.04], $model->price);
        self::assertNull($list->limit);
    }

    public function testListKeepsTheLimit(): void {
        $list = PeerModelList::parse(['models' => [], 'limit' => ['usd' => 2.5, 'tokens' => null, 'period' => 'week',
            'usedUsd' => 0.5, 'usedTokens' => 1200, 'resetsAt' => 1_800_000_000]]);
        self::assertSame(['usd' => 2.5, 'tokens' => null, 'period' => 'week', 'usedUsd' => 0.5, 'usedTokens' => 1200,
            'resetsAt' => 1_800_000_000], $list->limit);
        self::assertNull(PeerModelList::parse('nonsense')->limit);
    }

    public function testListIsCapped(): void {
        $models = [];
        for ($i = 0; $i < 2500; $i++) {
            $models[] = self::model('m' . $i);
        }
        self::assertCount(A2a::MODELS_MAX, PeerModelList::parse(['models' => $models])->models);
    }

    public function testModelRoundTrip(): void {
        $model = PeerModelList::parse(['models' => [self::model('opus')]])->models[0];
        self::assertEquals($model, PeerModelList::parse(['models' => [$model->toArray()]])->models[0]);
        self::assertContains('film', PeerModel::KINDS);
    }

    public function testErrorRoundTrip(): void {
        $error = new ModelCallError('rate_limited', 'limit', 3.0, 1_800_000_000);
        $rpc = A2a::error(7, A2a::ERR_LIMIT, 'x', $error->data());
        $back = ModelCallError::fromRpc($rpc['error']);
        self::assertSame('rate_limited', $back->kind);
        self::assertSame('limit', $back->reason);
        self::assertSame(3.0, $back->retryAfter);
        self::assertSame(1_800_000_000, $back->resetsAt);
        self::assertSame(A2a::ERR_LIMIT, $back->rpcCode);

        $bare = ModelCallError::fromRpc(['code' => -32000, 'message' => 'no']);
        self::assertSame('unknown', $bare->kind);
        self::assertNull($bare->reason);

        foreach ([-1, 86_401] as $retry) {
            $odd = ModelCallError::fromRpc(['code' => A2a::ERR_BUSY, 'message' => 'x',
                'data' => ['kind' => 'nonsense', 'reason' => 'whatever', 'retryAfter' => $retry]]);
            self::assertNull($odd->retryAfter);
            self::assertSame('unknown', $odd->kind);
            self::assertNull($odd->reason);
        }
    }

    public function testErrorWithoutDataKeepsTheOldShape(): void {
        self::assertSame(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32050, 'message' => 'm']],
            A2a::error(1, A2a::ERR_UNAUTHORIZED, 'm'));
    }
}
