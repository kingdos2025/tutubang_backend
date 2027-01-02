<?php

namespace Tests\Unit;

use App\Models\ChatMessage;
use App\Services\Mvu\YamlLiteParser;
use App\Services\MvuService;
use PHPUnit\Framework\TestCase;

class MvuUpdateVariableTest extends TestCase
{
    private function fixture(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2).'/tests/fixtures/'.$name);
    }

    private function sampleRaw(): string
    {
        return <<<'TEXT'
## 七色折界·破晓

路灯熄灭的第七秒，露米娜终于明白。

“那就让光学会折叠！”

<UpdateVariable>
<Analysis>
1. 事件核销：完成战斗。
2. 战局攻防：韧性归零，扣除30点魔力。
</Analysis>
<JSONPatch>
[
  { "op": "replace", "path": "/世界/当前关卡/名称", "value": "噬影魔·诺克斯" },
  { "op": "replace", "path": "/世界/当前关卡/Boss基础强度", "value": 78 },
  { "op": "replace", "path": "/世界/当前关卡/Boss韧性值", "value": 0 },
  { "op": "replace", "path": "/世界/当前关卡/战斗类型", "value": "魔物" },
  { "op": "replace", "path": "/世界/当前关卡/核心主题", "value": ["魔力吸收", "暗影分裂"] },
  { "op": "replace", "path": "/世界/威胁等级", "value": 3 },
  { "op": "replace", "path": "/进程/阶段", "value": "战后处理" },
  { "op": "replace", "path": "/主角/核心状态/变身状态", "value": true },
  { "op": "replace", "path": "/主角/核心状态/当前战斗姿态", "value": "非战斗" },
  { "op": "replace", "path": "/主角/核心状态/净化之力", "value": 0 },
  { "op": "delta", "path": "/主角/核心状态/魔力值/当前", "value": -30 },
  { "op": "replace", "path": "/主角/战斗临时/当前战斗日志", "value": "必杀终结！|噬影魔·诺克斯被七色折界净解|T:ULT" },
  { "op": "replace", "path": "/主角/生理状态/当前生理动态", "value": "魔力燃尽，指尖残留细小明灭的虹光" }
]
</JSONPatch>
</UpdateVariable>
TEXT;
    }

    private function baseState(): array
    {
        return [
            '世界' => [
                '当前关卡' => [
                    '名称' => '旧关卡',
                    'Boss基础强度' => 70,
                    'Boss韧性值' => 10,
                    '战斗类型' => '未知',
                    '核心主题' => [],
                ],
                '威胁等级' => 2,
            ],
            '进程' => ['阶段' => '战斗中'],
            '主角' => [
                '核心状态' => [
                    '变身状态' => false,
                    '当前战斗姿态' => '战斗',
                    '净化之力' => 100,
                    '魔力值' => ['当前' => 100],
                ],
                '战斗临时' => ['当前战斗日志' => '旧日志'],
                '生理状态' => ['当前生理动态' => '正常'],
            ],
        ];
    }

    public function test_splits_the_standard_sample_into_body_analysis_and_patches(): void
    {
        $parsed = (new MvuService())->parse($this->fixture('mvu_sample_reply.md'));

        $this->assertTrue($parsed['has_update']);
        $this->assertCount(1, $parsed['blocks']);
        $this->assertCount(13, $parsed['patches']);
        $this->assertStringStartsWith('## 七色折界·破晓', $parsed['body']);
        $this->assertStringEndsWith('消失在了这场破晓之中。', $parsed['body']);
        $this->assertStringNotContainsString('<UpdateVariable>', $parsed['body']);
        $this->assertStringNotContainsString('<JSONPatch>', $parsed['body']);
        $this->assertStringContainsString('事件核销', $parsed['analysis']);
        $this->assertSame('replace', $parsed['patches'][0]['op']);
        $this->assertSame('噬影魔·诺克斯', $parsed['patches'][0]['value']);
        $this->assertSame('delta', $parsed['patches'][10]['op']);
        $this->assertSame(-30, $parsed['patches'][10]['value']);
        $this->assertSame([], $parsed['errors']);
    }

    public function test_applies_all_sample_patches_to_the_state_without_mutating_the_original(): void
    {
        $service = new MvuService();
        $base = $this->baseState();
        $original = $base;
        $parsed = $service->parse($this->sampleRaw());
        $result = $service->applyPatches($base, $parsed['patches']);

        $this->assertSame($original, $base);
        $this->assertSame([], $result['warnings']);
        $this->assertSame(13, $result['applied']);
        $this->assertSame('噬影魔·诺克斯', $result['state']['世界']['当前关卡']['名称']);
        $this->assertSame(78, $result['state']['世界']['当前关卡']['Boss基础强度']);
        $this->assertSame(0, $result['state']['世界']['当前关卡']['Boss韧性值']);
        $this->assertSame(['魔力吸收', '暗影分裂'], $result['state']['世界']['当前关卡']['核心主题']);
        $this->assertSame('战后处理', $result['state']['进程']['阶段']);
        $this->assertTrue($result['state']['主角']['核心状态']['变身状态']);
        $this->assertSame(0, $result['state']['主角']['核心状态']['净化之力']);
        $this->assertSame(70, $result['state']['主角']['核心状态']['魔力值']['当前']);
        $this->assertStringContainsString('100 → 70', $result['display']['主角.核心状态.魔力值.当前']);
        $this->assertStringContainsString('-30', $result['display']['主角.核心状态.魔力值.当前']);
    }

    public function test_handles_fenced_json_multiple_blocks_and_parse_errors(): void
    {
        $service = new MvuService();
        $raw = "第一段\n<UpdateVariable><Analysis>A1</Analysis><JSONPatch>\n```json\n[{\"op\":\"replace\",\"path\":\"/a\",\"value\":1}]\n```\n</JSONPatch></UpdateVariable>\n第二段\n<updatevariable><Analysis>A2</Analysis><JsonPatch>[{\"op\":\"delta\",\"path\":\"/b\",\"value\":2}]</JsonPatch></updatevariable>";
        $parsed = $service->parse($raw);
        $this->assertCount(2, $parsed['blocks']);
        $this->assertSame(1, $parsed['patches'][0]['value']);
        $this->assertSame(2, $parsed['patches'][1]['value']);
        $this->assertStringContainsString('第一段', $parsed['body']);
        $this->assertStringContainsString('第二段', $parsed['body']);
        $this->assertStringNotContainsString('```json', $parsed['body']);

        $bad = $service->parse("正文\n<UpdateVariable><JSONPatch>[{bad}]</JSONPatch></UpdateVariable>");
        $this->assertTrue($bad['has_update']);
        $this->assertSame('正文', $bad['body']);
        $this->assertSame([], $bad['patches']);
        $this->assertStringContainsString('JSON', $bad['errors'][0]);

        $unclosed = $service->parse("正文\n<UpdateVariable><Analysis>还在写");
        $this->assertTrue($unclosed['unclosed']);
        $this->assertSame('正文', $unclosed['body']);
    }

    public function test_replace_upserts_new_paths_and_supports_array_operations(): void
    {
        $service = new MvuService();
        $result = $service->applyPatches(['列表' => [], '对象' => []], [
            ['op' => 'replace', 'path' => '/新增/键', 'value' => '值'],
            ['op' => 'insert', 'path' => '/列表/-', 'value' => '第二项'],
            ['op' => 'insert', 'path' => '/列表/0', 'value' => '第一项'],
            ['op' => 'insert', 'path' => '/对象/新键', 'value' => 1],
            ['op' => 'copy', 'from' => '/对象/新键', 'path' => '/对象/副本'],
            ['op' => 'move', 'from' => '/对象/副本', 'path' => '/对象/移动后'],
            ['op' => 'remove', 'path' => '/对象/新键'],
        ]);

        $this->assertSame('值', $result['state']['新增']['键']);
        $this->assertSame(['第一项', '第二项'], $result['state']['列表']);
        $this->assertSame(['移动后' => 1], $result['state']['对象']);
        $this->assertStringContainsString('已删除', $result['display']['对象.新键']);
    }

    public function test_lenient_mode_reports_missing_delta_and_readonly_paths_without_crashing(): void
    {
        $service = new MvuService();
        $result = $service->applyPatches(['数值' => '不是数字'], [
            ['op' => 'delta', 'path' => '/缺失', 'value' => 2],
            ['op' => 'delta', 'path' => '/数值', 'value' => 2],
            ['op' => 'replace', 'path' => '/_只读', 'value' => 'x'],
            ['op' => 'unknown', 'path' => '/数值', 'value' => 1],
            ['op' => 'test', 'path' => '/数值', 'value' => '不是数字'],
        ]);
        $this->assertSame(['数值' => '不是数字'], $result['state']);
        $this->assertSame(1, $result['applied']);
        $this->assertGreaterThanOrEqual(4, count($result['warnings']));
        $this->assertStringContainsString('delta', $result['warnings'][0]);
        $this->assertStringContainsString('只读变量', $result['warnings'][2]);
    }

    public function test_first_delta_into_preinitialized_kink_experience_bootstraps_schema_node(): void
    {
        $service = new MvuService();
        $result = $service->applyPatches([
            '主角' => ['快感状态' => ['快感值' => 0, '污染度' => 0]],
        ], [
            ['op' => 'delta', 'path' => '/主角/快感状态/性癖/胸部开发/经验', 'value' => 15],
            ['op' => 'delta', 'path' => '/主角/快感状态/性癖/爱抚&前戏/经验', 'value' => 10],
            ['op' => 'delta', 'path' => '/主角/快感状态/性癖/胸部开发/经验', 'value' => 5],
        ]);

        $this->assertSame([], $result['warnings']);
        $this->assertSame(3, $result['applied']);
        $kinks = $result['state']['主角']['快感状态']['性癖'];
        $this->assertSame(20, $kinks['胸部开发']['经验']);
        $this->assertSame(0, $kinks['胸部开发']['等级']);
        $this->assertSame(10, $kinks['爱抚&前戏']['经验']);
        $this->assertSame(0, $kinks['爱抚&前戏']['等级']);
        $this->assertStringContainsString('15 → 20', $result['display']['主角.快感状态.性癖.胸部开发.经验']);
        $this->assertStringContainsString('∅ → 10', $result['display']['主角.快感状态.性癖.爱抚&前戏.经验']);
    }

    public function test_strict_mode_throws_for_missing_targets(): void
    {
        $service = new MvuService();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('替换目标不存在');
        $service->applyPatches([], [['op' => 'replace', 'path' => '/a', 'value' => 1]], false);
    }

    public function test_parses_stored_message_with_meta_or_legacy_raw_block(): void
    {
        $service = new MvuService();
        $clean = new ChatMessage([
            'role' => 'assistant',
            'content' => '只有正文',
            'meta' => ['mvu' => ['analysis' => '分析', 'patches' => [['op' => 'replace', 'path' => '/a', 'value' => 1]], 'warnings' => []]],
        ]);
        $parsed = $service->parseStoredMessage($clean);
        $this->assertTrue($parsed['has_update']);
        $this->assertSame('只有正文', $parsed['body']);
        $this->assertSame('分析', $parsed['analysis']);
        $this->assertCount(1, $parsed['patches']);

        $legacy = new ChatMessage([
            'role' => 'assistant',
            'content' => "旧正文\n<UpdateVariable><Analysis>x</Analysis><JSONPatch>[{\"op\":\"replace\",\"path\":\"/a\",\"value\":2}]</JSONPatch></UpdateVariable>",
            'meta' => null,
        ]);
        $this->assertSame('旧正文', $service->messageBody($legacy));
        $this->assertSame(2, $service->parseStoredMessage($legacy)['patches'][0]['value']);
    }

    public function test_yaml_lite_parser_reads_mvu_initvar_shapes(): void
    {
        $yaml = <<<'YAML'
世界:
  当前时间: 2024-04-08 10:45
  当前地点: 私立风祭学院
  近期事务:
    转学生安置: 亚丝娜刚刚转入
主角:
  好感度: 35
  标签: [校园, 魔法]
  背包:
    创可贴:
      描述: "钱包夹层里的创可贴"
      数量: 1
  列表:
    - 第一项
    - key: value
YAML;
        $parsed = (new YamlLiteParser())->parse($yaml);
        $this->assertSame('2024-04-08 10:45', $parsed['世界']['当前时间']);
        $this->assertSame('亚丝娜刚刚转入', $parsed['世界']['近期事务']['转学生安置']);
        $this->assertSame(35, $parsed['主角']['好感度']);
        $this->assertSame(['校园', '魔法'], $parsed['主角']['标签']);
        $this->assertSame('钱包夹层里的创可贴', $parsed['主角']['背包']['创可贴']['描述']);
        $this->assertSame(1, $parsed['主角']['背包']['创可贴']['数量']);
        $this->assertSame(['第一项', ['key' => 'value']], $parsed['主角']['列表']);
    }

    public function test_initvar_json_and_prompt_macros_are_rendered(): void
    {
        $service = new MvuService();
        $state = $service->parseInitVar("```json\n{\"主角\":{\"好感度\":35,\"\$隐藏\":\"x\"},\"世界\":{\"时间\":\"10:00\"}}\n```");
        $this->assertSame(35, $state['主角']['好感度']);

        $this->assertSame('好感度：35', $service->renderPromptMacros('好感度：{{format_message_variable::stat_data.主角.好感度}}', $state));
        $this->assertStringContainsString('"时间": "10:00"', $service->renderPromptMacros('状态：{{format_message_variable::stat_data}}', $state));
        $this->assertStringNotContainsString('$隐藏', $service->formatPromptState($state));
        $this->assertStringContainsString('<status_current_variable>', $service->promptStateBlock($state));
    }
}
