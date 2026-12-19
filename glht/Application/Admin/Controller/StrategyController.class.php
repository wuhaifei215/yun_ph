<?php
/**
 * 策略管理控制器
 * 用于配置金额档位通道路由策略
 *
 * @author 系统开发
 * @date 2026-04-10
 */

namespace Admin\Controller;

use Org\Net\UserLogService;
use Think\Page;

class StrategyController extends BaseController
{
    /**
     * 策略类型映射
     */
    protected $typeMap = [
        1 => '代收',
        2 => '代付',
    ];

    public function __construct()
    {
        parent::__construct();
        $this->assign("Public", MODULE_NAME);
        $this->assign('typeMap', $this->typeMap);
    }

    /**
     * 代收策略列表（菜单入口）
     */
    public function collection()
    {
        $this->redirect('index', ['type' => 1]);
    }

    /**
     * 代付策略列表（菜单入口）
     */
    public function withdrawal()
    {
        $this->redirect('index', ['type' => 2]);
    }

    /**
     * 策略列表
     */
    public function index()
    {
        UserLogService::HTwrite(1, '查看策略列表', '查看策略列表');

        $type = I('get.type', 1, 'intval');
        $status = I('get.status', '');
        $currency = I('get.currency', C('DEFAULT_COUNTRY'), 'trim,string,strip_tags,htmlspecialchars');
        $productId = I('get.product_id', 0, 'intval');
        $typename = isset($this->typeMap[$type]) ? $this->typeMap[$type] : '代收';

        $where = ['type' => $type];
        if ($status !== '') {
            $where['status'] = $status;
        }
        if ($currency !== '') {
            $where['currency'] = $currency;
        }
        if ($productId > 0) {
            $where['productid'] = $productId;
        }

        // 国家列表
        $country = M('Country')->where(['status' => 1])->select();
        $this->assign('country', $country);
        $this->assign('currency', $currency);

        $count = M('Strategy')->where($where)->count();
        $size = 15;
        $rows = I('get.rows', $size, 'intval');
        if (!$rows) {
            $rows = $size;
        }

        $Page = new Page($count, $rows);
        $list = M('Strategy')
            ->where($where)
            ->limit($Page->firstRow . ',' . $Page->listRows)
            ->order('id DESC')
            ->select();

        // 获取每个策略的档位数量
        foreach ($list as $k => $v) {
            $list[$k]['product'] = $v['productid'] ? M('Product')->field('id,name,code')->find($v['productid']) : null;
            $tierCount = M('StrategyTier')->where(['strategyid' => $v['id']])->count();
            $list[$k]['tier_count'] = $tierCount;

            // 获取使用该策略的商户数量
            $memberCount = M('MemberStrategy')->where(['strategyid' => $v['id'], 'type' => $v['type']])->count();
            $list[$k]['member_count'] = $memberCount;
        }

        $this->assign('type', $type);
        $this->assign('typename', $typename);
        $this->assign('status', $status);
        $this->assign('productId', $productId);
        $this->assign('products', M('Product')->where(['status' => 1])->field('id,name,code,paytype')->order('id DESC')->select());
        $this->assign('rows', $rows);
        $this->assign('list', $list);
        $this->assign('page', $Page->show());
        $this->display();
    }

    /**
     * 添加/编辑策略
     */
    public function edit()
    {
        // 获取国家列表
        $country = M('Country')->where(['status' => 1])->select();
        $this->assign('country', $country);

        if (IS_POST) {
            $id = I('post.id', 0, 'intval');
            $name = I('post.name', '', 'trim');
            $productId = I('post.productid', 0, 'intval');
            $currency = I('post.currency', '', 'trim,string,strip_tags,htmlspecialchars');
            $type = I('post.type', 1, 'intval');
            $status = I('post.status', 1, 'intval');

            if (empty($name)) {
                $this->ajaxReturn(['status' => 0, 'msg' => '策略名称不能为空']);
            }
            $product = M('Product')->where(['id' => $productId, 'status' => 1])->find();
            if (!$product) {
                $this->ajaxReturn(['status' => 0, 'msg' => '请选择有效产品']);
            }
            if (!M('Country')->where(['currency' => $currency, 'status' => 1])->find()) {
                $this->ajaxReturn(['status' => 0, 'msg' => '请选择有效国家']);
            }
            if (!in_array($type, [1, 2], true)) {
                $this->ajaxReturn(['status' => 0, 'msg' => '策略类型错误']);
            }

            $data = [
                'name' => $name,
                'productid' => $productId,
                'currency' => $currency,
                'type' => $type,
                'status' => $status,
            ];

            if ($id > 0) {
                $oldStrategy = M('Strategy')->find($id);
                if (!$oldStrategy) {
                    $this->ajaxReturn(['status' => 0, 'msg' => '策略不存在']);
                }
                if (intval($oldStrategy['type']) !== $type) {
                    $this->ajaxReturn(['status' => 0, 'msg' => '策略类型不可修改']);
                }
                if ((intval($oldStrategy['productid']) !== $productId || $oldStrategy['currency'] !== $currency)
                    && M('MemberStrategy')->where(['strategyid' => $id])->count() > 0) {
                    $this->ajaxReturn(['status' => 0, 'msg' => '已被商户使用的策略不能修改产品或国家']);
                }
                $data['updatetime'] = date('Y-m-d H:i:s');
                $res = M('Strategy')->where(['id' => $id])->save($data);
                if ($res) {
                    UserLogService::HTwrite(3, '编辑策略', '编辑策略（' . $id . '）：' . $name);
                    $this->clearStrategyRedisCache($id);
                }
            } else {
                $data['createtime'] = date('Y-m-d H:i:s');
                $res = M('Strategy')->add($data);
                if ($res) {
                    UserLogService::HTwrite(2, '添加策略', '添加策略：' . $name);
                }
            }

            $this->ajaxReturn(['status' => $res ? 1 : 0, 'msg' => $res ? '操作成功' : '操作失败']);
        }

        $id = I('get.id', 0, 'intval');
        $type = I('get.type', 1, 'intval');
        $typename = isset($this->typeMap[$type]) ? $this->typeMap[$type] : '代收';

        if ($id > 0) {
            $info = M('Strategy')->find($id);
            $this->assign('info', $info);
        }

        $this->assign('type', $type);
        $this->assign('typename', $typename);
        $this->assign('products', M('Product')->where(['status' => 1])->field('id,name,code,paytype')->order('id DESC')->select());
        $this->display();
    }

    /**
     * 删除策略
     */
    public function del()
    {
        if (IS_POST) {
            $id = I('post.id', 0, 'intval');
            if ($id <= 0) {
                $this->ajaxReturn(['status' => 0, 'msg' => '参数错误']);
            }

            // 检查是否有商户正在使用该策略
            $strategy = M('Strategy')->find($id);
            if (!$strategy) {
                $this->ajaxReturn(['status' => 0, 'msg' => '策略不存在']);
            }

            $memberCount = M('MemberStrategy')->where(['strategyid' => $id, 'type' => $strategy['type']])->count();
            if ($memberCount > 0) {
                $this->ajaxReturn(['status' => 0, 'msg' => '该策略已被 ' . $memberCount . ' 个商户使用，无法删除']);
            }

            // 删除策略档位
            M('StrategyTier')->where(['strategyid' => $id])->delete();

            // 删除策略
            $res = M('Strategy')->where(['id' => $id])->delete();
            if ($res) {
                $this->clearStrategyRedisCache($id);
                UserLogService::HTwrite(4, '删除策略', '删除策略（' . $id . '）');
                $this->ajaxReturn(['status' => 1, 'msg' => '删除成功']);
            } else {
                $this->ajaxReturn(['status' => 0, 'msg' => '删除失败']);
            }
        }
    }

    /**
     * 策略档位管理
     */
    public function tierList()
    {
        $strategyId = I('get.strategyid', 0, 'intval');
        if ($strategyId <= 0) {
            $this->error('参数错误');
        }

        $strategy = M('Strategy')->find($strategyId);
        if (!$strategy) {
            $this->error('策略不存在');
        }

        $typename = isset($this->typeMap[$strategy['type']]) ? $this->typeMap[$strategy['type']] : '代收';

        $list = M('StrategyTier')
            ->where(['strategyid' => $strategyId])
            ->order('sort ASC, tier_min ASC')
            ->select();

        // 获取通道信息
        foreach ($list as $k => $v) {
            $channelDisplay = [];
            if (!empty($v['channel_config'])) {
                $channelConfig = json_decode($v['channel_config'], true);
                if (is_array($channelConfig)) {
                    foreach ($channelConfig as $item) {
                        if ($strategy['type'] == 1) {
                            $channel = M('Channel')->where(['id' => $item['channel_id']])->find();
                        } else {
                            $channel = M('PayForAnother')->where(['id' => $item['channel_id']])->find();
                        }
                        if ($channel) {
                            $channelDisplay[] = $channel['title'] . '(' . $item['weight'] . ')';
                        }
                    }
                }
            }
            $list[$k]['channel_display'] = !empty($channelDisplay) ? implode(', ', $channelDisplay) : '-';
        }

        $this->assign('strategy', $strategy);
        $this->assign('typename', $typename);
        $this->assign('list', $list);
        $this->display();
    }

    /**
     * 添加/编辑策略档位
     */
    public function editTier()
    {
        if (IS_POST) {
            $id = I('post.id', 0, 'intval');
            $strategyId = I('post.strategyid', 0, 'intval');
            $tierName = I('post.tier_name', '', 'trim');
            $tierMin = I('post.tier_min', 0, 'floatval');
            $tierMax = I('post.tier_max', 0, 'floatval');
            $sort = I('post.sort', 100, 'intval');
            $status = I('post.status', 1, 'intval');
            $channelIds = I('post.channel_ids', '');
            $weights = I('post.weights', '');

            if ($strategyId <= 0) {
                $this->ajaxReturn(['status' => 0, 'msg' => '策略ID错误']);
            }
            if ($tierMin <= 0) {
                $this->ajaxReturn(['status' => 0, 'msg' => '最小金额必须大于0']);
            }
            if ($tierMax <= 0) {
                $this->ajaxReturn(['status' => 0, 'msg' => '最大金额必须大于0']);
            }
            if ($tierMin > $tierMax) {
                $this->ajaxReturn(['status' => 0, 'msg' => '最小金额不能大于最大金额']);
            }

            // 获取策略类型
            $strategy = M('Strategy')->find($strategyId);
            if (!$strategy) {
                $this->ajaxReturn(['status' => 0, 'msg' => '策略不存在']);
            }
            if ($id > 0 && !M('StrategyTier')->where(['id' => $id, 'strategyid' => $strategyId])->find()) {
                $this->ajaxReturn(['status' => 0, 'msg' => '档位不属于当前策略']);
            }
            $product = M('Product')->where([
                'id' => intval($strategy['productid']),
                'status' => 1,
            ])->find();
            if (!$product) {
                $this->ajaxReturn(['status' => 0, 'msg' => '策略关联的产品不存在或已关闭']);
            }
            // 构建通道配置
            $channelConfig = [];
            if (!empty($channelIds) && !empty($weights)) {
                $channelIdArr = explode(',', trim($channelIds, ','));
                $weightArr = explode(',', trim($weights, ','));
                foreach ($channelIdArr as $k => $channelId) {
                    $channelId = intval(trim($channelId));
                    $weight = isset($weightArr[$k]) ? intval(trim($weightArr[$k])) : 1;
                    if ($channelId > 0 && $weight > 0) {
                        $channelModel = $strategy['type'] == 1 ? M('Channel') : M('PayForAnother');
                        if (!$channelModel->where([
                            'id' => $channelId,
                            'status' => 1,
                            'paytype' => $product['paytype'],
                        ])->find()) {
                            $this->ajaxReturn(['status' => 0, 'msg' => '通道不属于当前产品或已关闭：' . $channelId]);
                        }
                        $channelConfig[] = [
                            'channel_id' => $channelId,
                            'weight' => $weight,
                        ];
                    }
                }
            }

            $data = [
                'strategyid' => $strategyId,
                'tier_name' => $tierName,
                'tier_min' => $tierMin,
                'tier_max' => $tierMax,
                'sort' => $sort,
                'status' => $status,
                'channel_config' => json_encode($channelConfig, JSON_UNESCAPED_UNICODE),
            ];

            if ($id > 0) {
                $data['updatetime'] = date('Y-m-d H:i:s');
                $res = M('StrategyTier')->where(['id' => $id])->save($data);
                if ($res) {
                    UserLogService::HTwrite(3, '编辑策略档位', '编辑策略档位（' . $id . '）：' . $tierName);
                }
            } else {
                $data['createtime'] = date('Y-m-d H:i:s');
                $res = M('StrategyTier')->add($data);
                if ($res) {
                    UserLogService::HTwrite(2, '添加策略档位', '添加策略档位：' . $tierName);
                }
            }

            if ($res) {
                $this->clearStrategyRedisCache($strategyId);
            }
            $this->ajaxReturn(['status' => $res ? 1 : 0, 'msg' => $res ? '操作成功' : '操作失败']);
        }

        $id = I('get.id', 0, 'intval');
        $strategyId = I('get.strategyid', 0, 'intval');

        if ($strategyId <= 0) {
            $this->error('参数错误');
        }

        $strategy = M('Strategy')->find($strategyId);
        if (!$strategy) {
            $this->error('策略不存在');
        }
        $product = M('Product')->where([
            'id' => intval($strategy['productid']),
            'status' => 1,
        ])->find();
        if (!$product) {
            $this->error('策略关联的产品不存在或已关闭');
        }
        // 当前数据模型通过 paytype 关联产品与实际通道。
        $channelWhere = [
            'status' => 1,
            'paytype' => $product['paytype'],
        ];
        if ($strategy['type'] == 1) {
            $channels = M('Channel')->where($channelWhere)->field('id,title,rate')->select();
        } else {
            $channels = M('PayForAnother')->where($channelWhere)->field('id,title')->select();
        }

        if ($id > 0) {
            $info = M('StrategyTier')->find($id);
            if ($info && !empty($info['channel_config'])) {
                $info['channel_config_arr'] = json_decode($info['channel_config'], true);
            }
            $this->assign('info', $info);
        }

        $this->assign('strategy', $strategy);
        $this->assign('product', $product);
        $this->assign('channels', $channels);
        $this->display();
    }

    /**
     * 删除策略档位
     */
    public function delTier()
    {
        if (IS_POST) {
            $id = I('post.id', 0, 'intval');
            if ($id <= 0) {
                $this->ajaxReturn(['status' => 0, 'msg' => '参数错误']);
            }

            $tier = M('StrategyTier')->find($id);
            $strategy = $tier ? M('Strategy')->find($tier['strategyid']) : null;
            $res = M('StrategyTier')->where(['id' => $id])->delete();
            if ($res) {
                if ($strategy) {
                    $this->clearStrategyRedisCache($strategy['id']);
                }
                UserLogService::HTwrite(4, '删除策略档位', '删除策略档位（' . $id . '）');
                $this->ajaxReturn(['status' => 1, 'msg' => '删除成功']);
            } else {
                $this->ajaxReturn(['status' => 0, 'msg' => '删除失败']);
            }
        }
    }

    /**
     * 商户策略分配
     */
    public function assignMember()
    {
        if (IS_POST) {
            $userid = I('post.userid', 0, 'intval');
            $type = I('post.type', 1, 'intval');
            $productIds = I('post.productids/a', []);
            $strategyIds = I('post.strategyids/a', []);

            if ($userid <= 0) {
                $this->ajaxReturn(['status' => 0, 'msg' => '商户ID错误']);
            }
            if (!in_array($type, [1, 2], true)) {
                $this->ajaxReturn(['status' => 0, 'msg' => '策略类型错误']);
            }

            $member = M('Member')->find($userid);
            if (!$member) {
                $this->ajaxReturn(['status' => 0, 'msg' => '商户不存在']);
            }
            $memberCurrency = $this->memberCurrency($member);
            if ($memberCurrency === '') {
                $this->ajaxReturn(['status' => 0, 'msg' => '商户国家未配置有效币种']);
            }

            $selectedProductIds = array_values(array_unique(array_filter(array_map('intval', (array) $productIds))));
            $mappingModel = $type === 1 ? M('ProductUser') : M('UserPayForAnother');
            $openedProductIds = $mappingModel->where(['userid' => $userid, 'status' => 1])->getField('pid', true);
            $openedProductIds = array_values(array_unique(array_filter(array_map('intval', $openedProductIds ?: []))));
            $products = empty($openedProductIds) ? [] : M('Product')->where([
                'id' => ['in', $openedProductIds],
                'status' => 1,
            ])->field('id,name')->select();
            $productMap = [];
            foreach ($products ?: [] as $product) {
                $productMap[intval($product['id'])] = $product;
            }

            foreach ($selectedProductIds as $productId) {
                if (!isset($productMap[$productId])) {
                    $this->ajaxReturn(['status' => 0, 'msg' => '所选产品未开通或已关闭：' . $productId]);
                }
                $strategyId = isset($strategyIds[$productId]) ? intval($strategyIds[$productId]) : 0;
                if ($strategyId <= 0) {
                    $this->ajaxReturn(['status' => 0, 'msg' => '请选择产品“' . $productMap[$productId]['name'] . '”的策略']);
                }
                $strategy = M('Strategy')->where([
                    'id' => $strategyId,
                    'productid' => $productId,
                    'type' => $type,
                    'currency' => $memberCurrency,
                    'status' => 1,
                ])->find();
                if (!$strategy) {
                    $this->ajaxReturn(['status' => 0, 'msg' => '产品“' . $productMap[$productId]['name'] . '”的策略无效或已关闭']);
                }
            }

            $db = M();
            $db->startTrans();
            $changedProductIds = [];
            try {
                foreach (array_keys($productMap) as $productId) {
                    $where = ['userid' => $userid, 'productid' => $productId, 'type' => $type];
                    if (in_array($productId, $selectedProductIds, true)) {
                        $strategyId = intval($strategyIds[$productId]);
                        $existing = M('MemberStrategy')->where($where)->find();
                        if ($existing) {
                            $result = M('MemberStrategy')->where(['id' => $existing['id']])->save([
                                'strategyid' => $strategyId,
                                'type' => $type,
                                'status' => 1,
                                'updatetime' => date('Y-m-d H:i:s'),
                            ]);
                        } else {
                            $result = M('MemberStrategy')->add([
                                'userid' => $userid,
                                'productid' => $productId,
                                'strategyid' => $strategyId,
                                'type' => $type,
                                'status' => 1,
                                'createtime' => date('Y-m-d H:i:s'),
                            ]);
                        }
                        if ($result === false) {
                            throw new \RuntimeException('保存产品策略失败：' . $productMap[$productId]['name']);
                        }
                    } else {
                        $result = M('MemberStrategy')->where($where)->delete();
                        if ($result === false) {
                            throw new \RuntimeException('清除产品策略失败：' . $productMap[$productId]['name']);
                        }
                    }
                    $changedProductIds[] = $productId;
                }
                $db->commit();
            } catch (\Exception $e) {
                $db->rollback();
                $this->ajaxReturn(['status' => 0, 'msg' => $e->getMessage()]);
            }

            foreach ($changedProductIds as $productId) {
                $this->clearMemberStrategyRedisCache($userid, $productId, $type);
            }
            UserLogService::HTwrite(3, '分配商户策略', '为商户（' . $member['username'] . '）配置产品策略，共 ' . count($selectedProductIds) . ' 个产品');

            $this->ajaxReturn(['status' => 1, 'msg' => '操作成功，已配置 ' . count($selectedProductIds) . ' 个产品策略']);
        }

        $userid = I('get.userid', 0, 'intval');
        $type = I('get.type', 1, 'intval');
        $typename = isset($this->typeMap[$type]) ? $this->typeMap[$type] : '代收';

        if ($userid <= 0) {
            $this->error('参数错误');
        }

        $member = M('Member')->find($userid);
        if (!$member) {
            $this->error('商户不存在');
        }
        $memberCurrency = $this->memberCurrency($member);
        $member['currency'] = $memberCurrency;

        $mappingModel = $type == 1 ? M('ProductUser') : M('UserPayForAnother');
        $productIds = $mappingModel->where(['userid' => $userid, 'status' => 1])->getField('pid', true);
        $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds ?: []))));
        $products = empty($productIds) ? [] : M('Product')->where([
            'id' => ['in', $productIds],
            'status' => 1,
        ])->field('id,name,code,paytype')->order('id ASC')->select();
        $products = $products ?: [];

        $currentRows = empty($productIds) ? [] : M('MemberStrategy')->where([
            'userid' => $userid,
            'productid' => ['in', $productIds],
            'type' => $type,
        ])->select();
        $currentMap = [];
        foreach ($currentRows ?: [] as $current) {
            $currentMap[intval($current['productid'])] = $current;
        }

        $strategyRows = empty($productIds) ? [] : M('Strategy')->where([
            'productid' => ['in', $productIds],
            'type' => $type,
            'status' => 1,
            'currency' => $memberCurrency,
        ])->field('id,name,productid')->order('id ASC')->select();
        $strategyMap = [];
        foreach ($strategyRows ?: [] as $strategy) {
            $strategyMap[intval($strategy['productid'])][] = $strategy;
        }

        foreach ($products as $key => $product) {
            $productId = intval($product['id']);
            $products[$key]['strategies'] = isset($strategyMap[$productId]) ? $strategyMap[$productId] : [];
            $products[$key]['current'] = isset($currentMap[$productId]) ? $currentMap[$productId] : null;
        }

        $this->assign('member', $member);
        $this->assign('products', $products);
        $this->assign('type', $type);
        $this->assign('typename', $typename);
        $this->display();
    }

    /**
     * 商户策略列表（批量管理）
     */
    public function memberList()
    {
        UserLogService::HTwrite(1, '查看商户策略列表', '查看商户策略列表');

        $type = I('get.type', 1, 'intval');
        $hasStrategy = I('get.has_strategy', '', 'trim,string,strip_tags,htmlspecialchars');
        $currency = I('get.currency', C('DEFAULT_COUNTRY'), 'trim,string,strip_tags,htmlspecialchars');
        $typename = isset($this->typeMap[$type]) ? $this->typeMap[$type] : '代收';

        // 构建查询条件
        $where = ['type' => $type, 'productid' => ['gt', 0]];
        if ($hasStrategy === '1') {
            // 有策略的商户
            $memberList = M('MemberStrategy')->where($where)->getField('userid', true);
            if (empty($memberList)) {
                $memberList = [0];
            }
            $memberWhere = ['id' => ['in', $memberList]];
        } elseif ($hasStrategy === '0') {
            // 无策略的商户
            $memberWithStrategy = M('MemberStrategy')->where($where)->getField('userid', true);
            if (!empty($memberWithStrategy)) {
                $memberWhere = ['id' => ['not in', $memberWithStrategy]];
            } else {
                $memberWhere = [];
            }
        } else {
            $memberWhere = [];
        }

        // 国家列表
        $country = M('Country')->where(['status' => 1])->select() ?: [];
        $countryById = [];
        $countryId = 0;
        foreach ($country as $item) {
            $countryById[intval($item['id'])] = $item;
            if ($item['currency'] === $currency) {
                $countryId = intval($item['id']);
            }
        }
        if ($currency !== '') {
            $memberWhere['country_id'] = $countryId;
        }
        $this->assign('country', $country);
        $this->assign('currency', $currency);

        // 获取商户列表
        $memberWhere['groupid'] = ['eq', 4]; // 排除测试账号
        $count = M('Member')->where($memberWhere)->count();
        $size = 50;
        $rows = I('get.rows', $size, 'intval');
        if (!$rows) {
            $rows = $size;
        }

        $Page = new Page($count, $rows);
        $members = M('Member')
            ->where($memberWhere)
            ->limit($Page->firstRow . ',' . $Page->listRows)
            ->order('id DESC')
            ->select();

        // 批量装配商户的产品策略，避免列表页逐行查询。
        $memberIds = [];
        foreach ($members ?: [] as $member) {
            $memberIds[] = intval($member['id']);
        }
        $memberStrategies = empty($memberIds) ? [] : M('MemberStrategy')->where([
            'userid' => ['in', $memberIds],
            'type' => $type,
            'productid' => ['gt', 0],
        ])->order('productid ASC')->select();
        $strategyIds = [];
        $configuredProductIds = [];
        foreach ($memberStrategies ?: [] as $memberStrategy) {
            if (intval($memberStrategy['strategyid']) > 0) {
                $strategyIds[] = intval($memberStrategy['strategyid']);
                $configuredProductIds[] = intval($memberStrategy['productid']);
            }
        }
        $strategyRows = empty($strategyIds) ? [] : M('Strategy')->where([
            'id' => ['in', array_values(array_unique($strategyIds))],
        ])->field('id,name')->select();
        $productRows = empty($configuredProductIds) ? [] : M('Product')->where([
            'id' => ['in', array_values(array_unique($configuredProductIds))],
        ])->field('id,name')->select();
        $strategyMap = [];
        $productMap = [];
        foreach ($strategyRows ?: [] as $strategy) {
            $strategyMap[intval($strategy['id'])] = $strategy;
        }
        foreach ($productRows ?: [] as $product) {
            $productMap[intval($product['id'])] = $product;
        }
        $memberConfigMap = [];
        foreach ($memberStrategies ?: [] as $memberStrategy) {
            $strategyId = intval($memberStrategy['strategyid']);
            $productId = intval($memberStrategy['productid']);
            if (isset($strategyMap[$strategyId], $productMap[$productId])) {
                $memberConfigMap[intval($memberStrategy['userid'])][] = [
                    'product' => $productMap[$productId],
                    'strategy' => $strategyMap[$strategyId],
                    'status' => intval($memberStrategy['status']),
                ];
            }
        }
        foreach ($members ?: [] as $key => $member) {
            $memberId = intval($member['id']);
            $members[$key]['strategy_configs'] = isset($memberConfigMap[$memberId]) ? $memberConfigMap[$memberId] : [];
            $countryRow = isset($countryById[intval($member['country_id'])]) ? $countryById[intval($member['country_id'])] : null;
            $members[$key]['currency'] = $countryRow ? $countryRow['title'] : '';
        }

        $this->assign('type', $type);
        $this->assign('typename', $typename);
        $this->assign('has_strategy', $hasStrategy);
        $this->assign('rows', $rows);
        $this->assign('list', $members);
        $this->assign('page', $Page->show());
        $this->display();
    }

    /**
     * 批量分配用户策略
     */
    public function batchAssign()
    {
        $type = I('get.type', 1, 'intval');
        $currency = I('get.currency', C('DEFAULT_COUNTRY'), 'trim,string,strip_tags,htmlspecialchars');
        $country = M('Country')->where(['status' => 1])->select() ?: [];
        $countryById = [];
        $countryId = 0;
        foreach ($country as $item) {
            $countryById[intval($item['id'])] = $item;
            if ($item['currency'] === $currency) {
                $countryId = intval($item['id']);
            }
        }

        // 获取商户列表（按国家筛选）
        $where = ['status' => 1];
        if ($currency !== '') {
            $where['country_id'] = $countryId;
        }
        $userList = M('Member')->where($where)->order('id desc')->select() ?: [];
        foreach ($userList as $key => $member) {
            $countryRow = isset($countryById[intval($member['country_id'])]) ? $countryById[intval($member['country_id'])] : null;
            $userList[$key]['currency'] = $countryRow ? $countryRow['currency'] : '';
        }

        $this->assign('type', $type);
        $this->assign('currency', $currency);
        $this->assign('country', $country);
        $this->assign('products', $this->getBatchProducts($type, $currency));
        $this->assign('userList', $userList);
        $this->display();
    }

    /**
     * 按包网批量分配策略
     */
    public function batchAssignByAgency()
    {
        $type = I('get.type', 1, 'intval');
        $currency = I('get.currency', C('DEFAULT_COUNTRY'), 'trim,string,strip_tags,htmlspecialchars');
        $country = M('Country')->where(['status' => 1])->select() ?: [];
        $countryId = 0;
        foreach ($country as $item) {
            if ($item['currency'] === $currency) {
                $countryId = intval($item['id']);
                break;
            }
        }

        // 获取包网列表（按国家筛选：只显示该国家有商户的包网）
        if ($currency !== '') {
            $memberAgencyIds = M('Member')->where(['status' => 1, 'country_id' => $countryId])->getField('agency_id', true);
            $memberAgencyIds = array_filter($memberAgencyIds ?: []);
            if (empty($memberAgencyIds)) {
                $memberAgencyIds = [0];
            }
            $agency = M('Agency')->where(['id' => ['in', $memberAgencyIds]])->select();
        } else {
            $agency = M('Agency')->select();
        }

        $this->assign('type', $type);
        $this->assign('currency', $currency);
        $this->assign('country', $country);
        $this->assign('products', $this->getBatchProducts($type, $currency));
        $this->assign('agency', $agency);
        $this->display();
    }

    /**
     * 保存批量分配的策略
     */
    public function saveBatchAssign()
    {
        if (!IS_POST) {
            $this->error('请求方式错误');
        }

        $ids = I('post.ids', '', 'trim');
        $type = I('post.type', 1, 'intval');
        $status = I('post.status', 1, 'intval');

        if (empty($ids)) {
            $this->error('请选择商户');
        }

        $useridArr = array_values(array_unique(array_filter(array_map('intval', explode(',', $ids)))));
        if (empty($useridArr)) {
            $this->error('商户ID格式不正确');
        }

        try {
            $assignments = $this->readBatchProductAssignments($type);
            $result = $this->applyBatchProductAssignments($useridArr, $type, $assignments, $status);
            UserLogService::HTwrite(1, '批量分配产品策略', "批量分配产品策略：类型={$type}，产品数=" . count($assignments) . "，新增={$result['inserted']}，更新={$result['updated']}，清除={$result['deleted']}，跳过={$result['skipped']}");
            $this->success($this->formatBatchAssignResult($result));
        } catch (\Exception $e) {
            $this->error('操作失败：' . $e->getMessage());
        }
    }


    /**
     * 按包网保存批量分配的策略
     */
    public function saveBatchAssignByAgency()
    {
        if (!IS_POST) {
            $this->error('请求方式错误');
        }

        $ids = I('post.ids', '', 'trim');
        $type = I('post.type', 1, 'intval');
        $status = I('post.status', 1, 'intval');
        $currency = I('post.currency', '', 'trim,string,strip_tags,htmlspecialchars');

        if (empty($ids)) {
            $this->error('请选择包网');
        }

        $agencyArr = array_values(array_unique(array_filter(array_map('intval', explode(',', $ids)))));
        if (empty($agencyArr)) {
            $this->error('包网ID格式不正确');
        }

        $memberWhere = ['agency_id' => ['in', $agencyArr], 'status' => 1];
        if ($currency !== '') {
            $memberWhere['country_id'] = $this->countryIdForCurrency($currency);
        }
        $members = M('Member')->where($memberWhere)->field('id')->select();
        if (empty($members)) {
            $this->error('所选包网下没有有效商户');
        }

        $useridArr = [];
        foreach ($members as $member) {
            $useridArr[] = intval($member['id']);
        }

        try {
            $assignments = $this->readBatchProductAssignments($type);
            $result = $this->applyBatchProductAssignments($useridArr, $type, $assignments, $status);
            UserLogService::HTwrite(1, '按包网批量分配产品策略', "按包网批量分配产品策略：类型={$type}，产品数=" . count($assignments) . "，包网数=" . count($agencyArr) . "，新增={$result['inserted']}，更新={$result['updated']}，清除={$result['deleted']}，跳过={$result['skipped']}");
            $this->success($this->formatBatchAssignResult($result));
        } catch (\Exception $e) {
            $this->error('操作失败：' . $e->getMessage());
        }
    }

    private function getBatchProducts($type, $currency)
    {
        $products = M('Product')->where(['status' => 1])->field('id,name,code,paytype')->order('id DESC')->select();
        $products = $products ?: [];

        $productIds = [];
        $productMap = [];
        foreach ($products as $product) {
            $productId = intval($product['id']);
            $productIds[] = $productId;
            $productMap[$productId] = $product;
        }

        $strategyWhere = [
            'productid' => ['in', $productIds],
            'type' => intval($type),
            'status' => 1,
        ];
        if ($currency !== '') {
            $strategyWhere['currency'] = $currency;
        }
        $strategies = empty($productIds) ? [] : M('Strategy')->where($strategyWhere)->field('id,name,productid,currency')->order('id ASC')->select();
        $strategyMap = [];
        foreach ($strategies ?: [] as $strategy) {
            $productId = intval($strategy['productid']);
            if (isset($productMap[$productId])) {
                $strategyMap[$productId][] = $strategy;
            }
        }

        foreach ($products as $key => $product) {
            $productId = intval($product['id']);
            $products[$key]['strategies'] = isset($strategyMap[$productId]) ? $strategyMap[$productId] : [];
        }
        return $products;
    }

    private function readBatchProductAssignments($type)
    {
        if (!in_array(intval($type), [1, 2], true)) {
            throw new \InvalidArgumentException('策略类型错误');
        }

        $productIds = I('post.productids/a', []);
        $strategyIds = I('post.strategyids/a', []);
        $productIds = array_values(array_unique(array_filter(array_map('intval', (array) $productIds))));
        if (empty($productIds)) {
            throw new \InvalidArgumentException('请至少选择一个产品');
        }

        $products = M('Product')->where([
            'id' => ['in', $productIds],
            'status' => 1,
        ])->field('id,name,paytype')->select();
        $productMap = [];
        foreach ($products ?: [] as $product) {
            $productMap[intval($product['id'])] = $product;
        }
        foreach ($productIds as $productId) {
            if (!isset($productMap[$productId])) {
                throw new \InvalidArgumentException('所选产品不存在或已关闭：' . $productId);
            }
            if (!array_key_exists($productId, (array) $strategyIds) || trim((string) $strategyIds[$productId]) === '') {
                throw new \InvalidArgumentException('请选择产品“' . $productMap[$productId]['name'] . '”的策略或清除操作');
            }
        }

        $selectedStrategyIds = [];
        foreach ($productIds as $productId) {
            $strategyId = intval($strategyIds[$productId]);
            if ($strategyId > 0) {
                $selectedStrategyIds[] = $strategyId;
            }
        }
        $strategies = empty($selectedStrategyIds) ? [] : M('Strategy')->where([
            'id' => ['in', array_values(array_unique($selectedStrategyIds))],
            'type' => intval($type),
            'status' => 1,
        ])->field('id,name,productid,currency')->select();
        $strategyMap = [];
        foreach ($strategies ?: [] as $strategy) {
            $strategyMap[intval($strategy['id'])] = $strategy;
        }

        $assignments = [];
        foreach ($productIds as $productId) {
            $strategyId = intval($strategyIds[$productId]);
            $strategy = $strategyId > 0 && isset($strategyMap[$strategyId]) ? $strategyMap[$strategyId] : null;
            if ($strategyId > 0 && (!$strategy || intval($strategy['productid']) !== $productId)) {
                throw new \InvalidArgumentException('产品“' . $productMap[$productId]['name'] . '”的策略无效或不匹配');
            }
            $assignments[$productId] = [
                'product' => $productMap[$productId],
                'strategy' => $strategy,
            ];
        }
        return $assignments;
    }

    private function applyBatchProductAssignments($useridArr, $type, $assignments, $status)
    {
        $useridArr = array_values(array_unique(array_filter(array_map('intval', (array) $useridArr))));
        $productIds = array_keys($assignments);
        $members = empty($useridArr) ? [] : M('Member')->where([
            'id' => ['in', $useridArr],
            'status' => 1,
        ])->field('id,country_id')->select();
        $memberMap = [];
        foreach ($members ?: [] as $member) {
            $memberMap[intval($member['id'])] = $member;
        }
        $countryCurrencyMap = [];
        foreach (M('Country')->where(['status' => 1])->field('id,currency')->select() ?: [] as $country) {
            $countryCurrencyMap[intval($country['id'])] = $country['currency'];
        }

        $mappingModel = intval($type) === 1 ? M('ProductUser') : M('UserPayForAnother');
        $openedRows = empty($memberMap) ? [] : $mappingModel->where([
            'userid' => ['in', array_keys($memberMap)],
            'pid' => ['in', $productIds],
            'status' => 1,
        ])->field('userid,pid')->select();
        $openedMap = [];
        foreach ($openedRows ?: [] as $opened) {
            $openedMap[intval($opened['userid']) . '_' . intval($opened['pid'])] = true;
        }

        $existingRows = empty($memberMap) ? [] : M('MemberStrategy')->where([
            'userid' => ['in', array_keys($memberMap)],
            'productid' => ['in', $productIds],
            'type' => intval($type),
        ])->select();
        $existingMap = [];
        foreach ($existingRows ?: [] as $existing) {
            $existingMap[intval($existing['userid']) . '_' . intval($existing['productid'])] = $existing;
        }

        $result = ['inserted' => 0, 'updated' => 0, 'deleted' => 0, 'skipped' => 0];
        $status = intval($status) === 1 ? 1 : 0;
        $changed = [];
        $db = M();
        $db->startTrans();
        try {
            foreach ($useridArr as $userid) {
                if (!isset($memberMap[$userid])) {
                    $result['skipped'] += count($assignments);
                    continue;
                }
                foreach ($assignments as $productId => $assignment) {
                    $key = $userid . '_' . $productId;
                    $strategy = $assignment['strategy'];
                    if (!$strategy) {
                        if (isset($existingMap[$key])) {
                            $saved = M('MemberStrategy')->where(['id' => $existingMap[$key]['id']])->delete();
                            if ($saved === false) {
                                throw new \RuntimeException('清除产品策略失败');
                            }
                            $result['deleted']++;
                            $changed[$key] = [$userid, $productId];
                        }
                        continue;
                    }

                    $countryId = intval($memberMap[$userid]['country_id']);
                    if (!isset($countryCurrencyMap[$countryId]) || $countryCurrencyMap[$countryId] !== $strategy['currency'] || !isset($openedMap[$key])) {
                        $result['skipped']++;
                        continue;
                    }

                    if (isset($existingMap[$key])) {
                        $saved = M('MemberStrategy')->where(['id' => $existingMap[$key]['id']])->save([
                            'strategyid' => intval($strategy['id']),
                            'type' => intval($type),
                            'status' => $status,
                            'updatetime' => date('Y-m-d H:i:s'),
                        ]);
                        if ($saved === false) {
                            throw new \RuntimeException('更新产品策略失败');
                        }
                        $result['updated']++;
                    } else {
                        $saved = M('MemberStrategy')->add([
                            'userid' => $userid,
                            'productid' => $productId,
                            'strategyid' => intval($strategy['id']),
                            'type' => intval($type),
                            'status' => $status,
                            'createtime' => date('Y-m-d H:i:s'),
                        ]);
                        if ($saved === false) {
                            throw new \RuntimeException('新增产品策略失败');
                        }
                        $result['inserted']++;
                    }
                    $changed[$key] = [$userid, $productId];
                }
            }
            $db->commit();
        } catch (\Exception $e) {
            $db->rollback();
            throw $e;
        }

        foreach ($changed as $item) {
            $this->clearMemberStrategyRedisCache($item[0], $item[1], $type);
        }
        return $result;
    }

    private function formatBatchAssignResult($result)
    {
        return "操作成功：新增 {$result['inserted']} 条，更新 {$result['updated']} 条，清除 {$result['deleted']} 条，跳过 {$result['skipped']} 条（产品未开通或国家不匹配）";
    }

    /**
     * 策略路由日志
     */
    public function routeLog()
    {
        UserLogService::HTwrite(1, '查看策略路由日志', '查看策略路由日志');

        $type = I('get.type', '');
        $userid = I('get.userid', 0, 'intval');
        $productId = I('get.productid', 0, 'intval');
        $startDate = I('get.startdate', '');
        $endDate = I('get.enddate', '');
        $outTradeNo = I('get.out_trade_no', '', 'strip_tags,htmlspecialchars');

        $where = [];
        if ($type !== '') {
            $where['type'] = $type;
        }
        if ($userid > 0) {
            $where['userid'] = $userid -10000;
        }
        if ($productId > 0) {
            $where['productid'] = $productId;
        }
        if (!empty($startDate)) {
            $where['createtime'] = ['egt', $startDate . ' 00:00:00'];
        }
        if (!empty($endDate)) {
            if (isset($where['createtime'])) {
                $where['createtime'] = ['between', [$startDate . ' 00:00:00', $endDate . ' 23:59:59']];
            } else {
                $where['createtime'] = ['elt', $endDate . ' 23:59:59'];
            }
        }
        if (!empty($outTradeNo)) {
            $where['out_trade_no'] = ['like', '%' . $outTradeNo . '%'];
        }

        $count = M('StrategyLog')->where($where)->count();
        $size = 50;
        $rows = I('get.rows', $size, 'intval');
        if (!$rows) {
            $rows = $size;
        }

        $Page = new Page($count, $rows);
        $list = M('StrategyLog')
            ->where($where)
            ->limit($Page->firstRow . ',' . $Page->listRows)
            ->order('id DESC')
            ->select();

        // 获取商户名称
        foreach ($list as $k => $v) {
            $member = M('Member')->find($v['userid']);
            $list[$k]['username'] = $member ? $member['username'] : '-';

            // 获取策略名称
            if ($v['strategyid'] > 0) {
                $strategy = M('Strategy')->find($v['strategyid']);
                $list[$k]['strategy_name'] = $strategy ? $strategy['name'] : '-';
            } else {
                $list[$k]['strategy_name'] = '-';
            }
            $product = !empty($v['productid']) ? M('Product')->field('id,name')->find($v['productid']) : null;
            $list[$k]['product_name'] = $product ? $product['name'] : '-';
        }

        $this->assign('type', $type);
        $this->assign('userid', $userid);
        $this->assign('productid', $productId);
        $this->assign('startdate', $startDate);
        $this->assign('enddate', $endDate);
        $this->assign('out_trade_no', $outTradeNo);
        $this->assign('rows', $rows);
        $this->assign('list', $list);
        $this->assign('page', $Page->show());
        $this->display();
    }

    /**
     * 清除策略缓存
     */
    public function clearCache()
    {
        if (IS_POST) {
            $strategyId = I('post.strategyid', 0, 'intval');
            try {
                $redis = $this->connectRedis();
                if (!$redis) {
                    $this->ajaxReturn(['status' => 0, 'msg' => 'Redis不可用，当前路由已自动使用数据库']);
                }

                if ($strategyId > 0) {
                    $redis->del('StrategyInfo_' . $strategyId);
                    $redis->del('StrategyTier_' . $strategyId . '_1');
                    $redis->del('StrategyTier_' . $strategyId . '_2');
                    $this->ajaxReturn(['status' => 1, 'msg' => '策略缓存已清除']);
                } else {
                    // 清除所有策略相关缓存
                    $keys = $redis->keys('Strategy*');
                    foreach ($keys as $key) {
                        $redis->del($key);
                    }
                    $keys2 = $redis->keys('MemberStrategy_*');
                    foreach ($keys2 as $key) {
                        $redis->del($key);
                    }
                    $this->ajaxReturn(['status' => 1, 'msg' => '所有策略缓存已清除']);
                }
            } catch (\Exception $e) {
                $this->ajaxReturn(['status' => 0, 'msg' => '清除缓存失败：' . $e->getMessage()]);
            }
        }
    }

    private function memberCurrency($member)
    {
        $countryId = isset($member['country_id']) ? intval($member['country_id']) : 0;
        if ($countryId <= 0) {
            return '';
        }
        $currency = M('Country')->where(['id' => $countryId, 'status' => 1])->getField('currency');
        return $currency ?: '';
    }

    private function countryIdForCurrency($currency)
    {
        if ($currency === '') {
            return 0;
        }
        $countryId = M('Country')->where(['currency' => $currency, 'status' => 1])->getField('id');
        return intval($countryId);
    }

    private function clearMemberStrategyRedisCache($userid, $productId, $type)
    {
        try {
            $redis = $this->connectRedis();
            if ($redis) {
                $redis->del('MemberStrategy_' . intval($userid) . '_' . intval($productId) . '_' . intval($type));
            }
        } catch (\Exception $e) {
        }
    }

    private function clearStrategyRedisCache($strategyId)
    {
        try {
            $redis = $this->connectRedis();
            if ($redis) {
                $redis->del('StrategyInfo_' . intval($strategyId));
                $redis->del('StrategyTier_' . intval($strategyId) . '_1');
                $redis->del('StrategyTier_' . intval($strategyId) . '_2');
            }
        } catch (\Exception $e) {
        }
    }

    /**
     * 连接Redis
     */
    private function connectRedis()
    {
        try {
            $redis = new \Redis();
            if (!$redis->connect(C('REDIS_HOST'), C('REDIS_PORT'))) {
                return null;
            }
            if (C('REDIS_PWD') && !$redis->auth(C('REDIS_PWD'))) {
                return null;
            }
            return $redis;
        } catch (\Exception $e) {
            return null;
        }
    }
}
