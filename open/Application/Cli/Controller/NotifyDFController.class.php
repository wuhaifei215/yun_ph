<?php

namespace Cli\Controller;

use \think\Controller;
use Think\Log;
use OrderStorage\Repository\LegacyDailyPayoutRepository;
use OrderStorage\Service\PayoutApplicationService;
use OrderStorage\Service\PayoutQueryService;

/**
 * @author mapeijian
 * @date   2018-06-06
 */
class NotifyDFController extends Controller
{
    public function __construct()
    {
        parent::__construct();
        //自动创建日志文件
        $filePath = './Runtime/Logs/Cli/';
        if(@mkdirs($filePath, 777)) {
            $destination = $filePath.'cli_notifyDF.log';
            if(!file_exists($destination)) {
                $handle = @fopen($destination,   'wb ');
                @fclose($handle);
            }
        }
    }
    public function index(){
        // echo "[" . date('Y-m-d H:i:s'). "] 自动代付任务触发\n";
        $redis = $this->redis_connect();
        //取出第一个
        $orderKey = $redis->lPop('notifyList_DF');
        // $orderKey = 'O2024102517355248952519503';
        if($orderKey ===false){
            // echo "[" . date('Y-m-d H:i:s'). "] 没有需要处理\n";
            return;
        }
        echo "orderId_" . $orderKey;
        $list_msg = $redis->get($orderKey);

        require_once dirname(__DIR__, 4) . '/packages/order-storage/bootstrap.php';
        $payoutRepository = new LegacyDailyPayoutRepository(D('Wttklist'));
        $payoutQueryService = new PayoutQueryService($payoutRepository);
        $payoutApplicationService = new PayoutApplicationService($payoutRepository);
        if(!empty($list_msg)){
            $wttklist =  json_decode($list_msg,true);
        }else{
            $wttklist = $payoutQueryService->findForAdmin($orderKey);
        }
        if(!$wttklist || empty($wttklist)){
            echo "[" . date('Y-m-d H:i:s'). "] 不需要处理\n";
            return false;
        }
        $return_array = [ // 返回字段
            "memberid" => $wttklist['userid'] + 10000, // 商户ID
            'orderid' => $wttklist["out_trade_no"], //支付流水号
            "transaction_id" => $wttklist['orderid'], // 订单号
            "amount" => $wttklist["money"], // 交易金额
            "datetime" => date("YmdHis"), // 交易时间
            "msg" => $wttklist['memo'], // 交易时间
        ];
        //判断状态
        if($wttklist['status'] == 2){
            $return_array['returncode'] = '00';
        }elseif ($wttklist['status'] == 4 || $wttklist['status'] == 6){
            $return_array['returncode'] = '11';
        }
    
        //预先写入数据
        $set = array(
            'notifycount' => $wttklist['notifycount'] + 1, // 回调次数+1
            'last_notify_time' => time()
        );
        $member_info = M('Member')->where(['id' => $wttklist['userid']])->find();
        if(!$member_info){
            PaymentLogs( 'Automatic_Notify','orderid: ' . $wttklist['orderid'] . ' 未查询到用户信息！ $wttklist: '.json_encode($wttklist));
            return false;
        }
        $sign = createSign($member_info['apikey'], $return_array);
        $return_array["sign"] = $sign;
        $res = http_post_json($wttklist['notifyurl'], $return_array);
        //日志输出
        
        PaymentLogs( 'Automatic_Notify','orderid: ' . $wttklist['orderid'] . " 通知地址：". $wttklist['notifyurl']."\r\n通知参数: ". json_encode($return_array)."\r\n返回内容: ".$res);
    
        if($res == 'OK'){
            $expectedStatus = (int) $wttklist['status'];
            $targetStatus = $expectedStatus === 2
                ? 3
                : ($expectedStatus === 4 ? 5 : $expectedStatus);
            $payoutApplicationService->transitionStatus(
                $orderKey,
                $expectedStatus,
                $targetStatus,
                $set
            );
            return true;
        }
        // echo "[" . date('Y-m-d H:i:s'). "] 自动代付任务结束\n\n";
    }
    
    /**
     * 创建签名
     * @param $Md5key
     * @param $list
     * @return string
     */
    protected function createSign($Md5key, $list)
    {
        ksort($list);
        $md5str = "";
        foreach ($list as $key => $val) {
            if (!empty($val)) {
                $md5str = $md5str . $key . "=" . $val . "&";
            }
        }
//        echo $md5str . "key=" . $Md5key;
        $sign = strtoupper(md5($md5str . "key=" . $Md5key));
        return $sign;
    }
    
    public function redis_connect(){
        //创建一个redis对象
        $redis = new \Redis();
        //连接 Redis 服务
        $redis->connect(C('REDIS_HOST'), C('REDIS_PORT'));
        //密码验证
        $redis->auth(C('REDIS_PWD'));
        //设置key-value
        // $redis->set('downloadList','111');
        // 设置键的过期时间为3600秒
        // $redis->expire('downloadList',3600);
        //获取value
        // $list = $redis->get('downloadList');
        
        // 在列表头部插入元素
        // $redis->lPush('list', 'value1');
        // 从列表左侧弹出元素
        // $redis->lPop('list');
        // 在列表尾部插入元素
        // $redis->rPush('list', 'value2');
        // 获取列表的长度
        // $length = $redis->lLen('list');
        // 获取列表的所有元素
        // $list = $redis->lRange('list', 0, -1);
        // 使用Redis的LRANGE命令获取分页数据
        // $list = $redis->lRange('list', $start, $end);
        // 使用SORT命令进行排序，这里以按value字典序升序为例
        // BY参数指定了使用哪个key的value作为sort的依据
        // GET参数指定了使用哪个key的value的哪部分作为排序的值
        // $redis->sort($key, ['by' => $key.*.*, 'get' => '#']));
        return $redis;
    }

}
