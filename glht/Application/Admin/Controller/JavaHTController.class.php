<?php
namespace Admin\Controller;
use Think\Controller;
use Think\Page;

class JavaHTController extends BaseController
{
    protected $user = '';
    protected $merchant = '';

    public function __construct()
    {
        parent::__construct();
        $this->user = M('payUser', '', 'mysql://tatech:66paysql@150.109.127.17:3306/pay#utf8');
        $this->merchant = M('merchantUser', '', 'mysql://tatech:66paysql@150.109.127.17:3306/pay#utf8');
    }

    //列表
    public function index()
    {
        // date_default_timezone_set('PRC');               //设置北京时间为默认时区
        $day_time = strtotime(date("Y-m-d"), time());    //当天零时时间戳

        $redis = new \Redis();        //创建一个redis对象
        $redis->connect('150.109.127.17', '6379');        //连接 Redis 服务
        $redis->auth('cooljava!@#89.');        //密码验证

        $where = [];
        $size = 15;
        $rows = I('get.rows', $size, 'intval');
        if (!$rows) {
            $rows = $size;
        }
        $page = max(1, I('get.p', 1, 'intval'));
        $rows = max(1, min(200, $rows));
        $pagesize = ($page - 1) * $rows;
        $id = I('get.id', 0, 'intval');
        if ($id) {
            $where['id'] = $id;
        }
        $limit = ' limit ' . $pagesize . ',' . $rows;
        $channel_account = M('channel_account')->field('mch_id,title')->where(['channel_id' => '213'])->select();
        foreach ($channel_account as $cv) {
            $account[$cv['mch_id']] = $cv['title'];
        }
        $count = $this->user->where($where)->count();
        $list = $this->user->where($where)->order('id desc')->limit($pagesize, $rows)->select();
        foreach ($list as $lk => $lv) {
            if ($account[$lv['userid']] != '') {
                $list[$lk]['online'] = $redis->get('auth_token_' . $lv['authtoken']);
                $list[$lk]['title'] = $account[$lv['userid']];
                //计算完成总额
                $sum = M('order')->where(['pay_channel_account' => $account[$lv['userid']], ['pay_status' => ['between', [1, 2]]]])->sum('pay_amount');
                if ($sum == 'null' || $sum == '') {
                    $sum = 0;
                }
                $list[$lk]['all_amount'] = sprintf('%.2f', $sum);

                //计算当日完成金额
                $day_amount = M('order')->where([
                    'pay_channel_account' => $account[$lv['userid']],
                    'pay_successdate' => ['gt', $day_time],
                    'pay_status' => ['neq', 0]
                ])->sum('pay_amount');
                if ($day_amount == 'null' || $day_amount == '') {
                    $day_amount = 0;
                }
                $list[$lk]['day_amount'] = sprintf('%.2f', $day_amount);
            }
        }
        $page = new Page($count, $rows);
        $this->assign('count', $count);
        $this->assign("list", $list);
        //取消令牌
        C('TOKEN_ON', false);
        $this->assign('page', $page->show());
        $this->display();
    }

    public function addclient()
    {
        if (IS_POST) {
            //防止跨站请求伪造
            if (parse_url($_SERVER['HTTP_REFERER'], PHP_URL_HOST) !== C('DOMAIN')) {
                $this->ajaxReturn(['status' => 0, 'msg' => 'Denied']);
            }
            $data = I("post.");
            foreach (['userid', 'authtoken', 'expiredate'] as $field) {
                if (!isset($data[$field]) || !is_string($data[$field])) {
                    $this->ajaxReturn(['status' => 0, 'msg' => '参数格式错误']);
                    return;
                }
            }
            if (isset($data['notifyaddress']) && !is_string($data['notifyaddress'])) {
                $this->ajaxReturn(['status' => 0, 'msg' => '通知地址格式错误']);
                return;
            }
            if (!$data["userid"]) {
                $this->ajaxReturn(['status' => 0, 'msg' => '请输入客户端Id!']);
            }
            if (!$data["authtoken"]) {
                $this->ajaxReturn(['status' => 0, 'msg' => '请输入授权码!']);
            }
            if (!$data["expiredate"]) {
                $this->ajaxReturn(['status' => 0, 'msg' => '请输入授权码过期时间']);
            }

            if ($this->user->where(['userid' => $data['userid']])->getField('id')) {
                $this->ajaxReturn(['status' => 0, 'msg' => '客户端已存在！']);
            }
            if ($this->user->where(['authtoken' => $data['authtoken']])->getField('id')) {
                $this->ajaxReturn(['status' => 0, 'msg' => '授权码已存在！']);
            }

            // 所有字段均使用模型绑定；只接受此功能实际需要的字段。
            $client = array_intersect_key($data, array_flip(['userid', 'authtoken', 'expiredate', 'notifyaddress']));
            $client += ['notifyaddress' => ''];
            try {
                $this->user->startTrans();
                if (!$this->user->add($client)
                    || !$this->merchant->add(['userid' => $data['userid'], 'effectivenesstype' => 1])) {
                    throw new \RuntimeException('Client creation failed');
                }
                $this->user->commit();
            } catch (\Throwable $error) {
                $this->user->rollback();
                $this->ajaxReturn(['status' => 0, 'msg' => '添加客户端失败']);
                return;
            }

            $this->ajaxReturn(['status' => true]);
        }
        $this->display();
    }

    public function editclient()
    {
        if (IS_POST) {
            if (parse_url($_SERVER['HTTP_REFERER'], PHP_URL_HOST) !== C('DOMAIN')) {
                $this->ajaxReturn(['status' => 0, 'msg' => 'Denied']);
            }
            $data = I("post.");
            foreach (['userid', 'authtoken', 'expiredate'] as $field) {
                if (!isset($data[$field]) || !is_string($data[$field])) {
                    $this->ajaxReturn(['status' => 0, 'msg' => '参数格式错误']);
                    return;
                }
            }
            if (isset($data['notifyaddress']) && !is_string($data['notifyaddress'])) {
                $this->ajaxReturn(['status' => 0, 'msg' => '通知地址格式错误']);
                return;
            }
            if (!$data["userid"]) {
                $this->ajaxReturn(['status' => 0, 'msg' => '请输入客户端Id!']);
            }
            if (!$data["authtoken"]) {
                $this->ajaxReturn(['status' => 0, 'msg' => '请输入授权码!']);
            }
            if (!$data["expiredate"]) {
                $this->ajaxReturn(['status' => 0, 'msg' => '请输入授权码过期时间']);
            }
            $id = I('post.id', 0, 'intval');
            if ($id <= 0) {
                $this->ajaxReturn(['status' => 0, 'msg' => '客户端Id无效']);
                return;
            }
            $client = array_intersect_key($data, array_flip(['userid', 'authtoken', 'expiredate', 'notifyaddress']));
            $change_result = $this->user->where(['id' => $id])->save($client);
            $this->ajaxReturn(['status' => $change_result]);

        } else {
            $id = I('id', 0, 'intval');
            $admin_info = $this->user->where(['id' => $id])->find();
            $this->assign('admin_info', $admin_info);
            $this->display();
        }
    }

    public function deleteclient()
    {
        if (parse_url($_SERVER['HTTP_REFERER'], PHP_URL_HOST) !== C('DOMAIN')) {
            $this->ajaxReturn(['status' => 0, 'msg' => 'Denied']);
        }
        $id = I('id', 0, 'intval');
        $admin = $this->user->where(['id' => $id])->field('id,userid')->find();
        if (!$admin) {
            $this->ajaxReturn(['status' => 0, 'msg' => '客户端不存在!']);
        }

        //删除商户设备表 `payUser` 数据
        $change_result = $this->user->where(['id' => $id])->delete();
        if ($change_result) {
            //删除商户表 `merchantUser` 数据
            $this->merchant->where(['userid' => $admin['userid']])->delete();
        }
        $this->ajaxReturn(['status' => $change_result]);
    }


}

?>
