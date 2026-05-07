<?php

namespace Cli\Controller;

use \think\Controller;
use Think\Log;

/**
 * @author mapeijian
 * @date   2018-06-06
 */
class QueryOrder2Controller extends Controller
{
    private $code = '';
    public function __construct()
    {
        parent::__construct();
        
        $matches = [];
        preg_match('/([\da-zA-Z\_]+)Controller$/', __CLASS__, $matches);
        $this->code = $matches[1];
    }

    public function index(){
        echo "[" . date('Y-m-d H:i:s'). "] 自动查询任务触发\r\n";
        // for ($i=0; $i<1; $i++)
        // {
            $this->do_index();
        // }
        echo "[" . date('Y-m-d H:i:s'). "] 自动查询任务结束\r\n\r\n";
    }
    public function do_index(){
        $OrderModel = D('Order');
        $success = $fail = 0;
        // $map['pay_memberid'] =['neq',2];
        $map['pay_status'] = 0;
        $map['num'] = 1;
        $map['pay_bankcode'] = ['between',[927, 928]];
        $map['pay_applydate'] = ['between',[time() - 3600 * 12, time()-600]];
        
        $lists = $OrderModel->getOrderByDateRange('id,pay_orderid,pay_tongdao,pay_status,num',$map, '0,100', 'id desc');
        // echo $OrderModel->getLastSql();
        
        log_place_order($this->code, '开始处理', "本次计划任务处理" . count($lists).'个订单');    //日志
        
        echo "本次计划任务处理".count($lists)."个订单\r\n";
        
        if(count($lists)>0){
            foreach($lists as $k => $v) {
                log_place_order($this->code, $v['pay_orderid'], '开始处理');    //日志
    
                $date = date('Ymd',strtotime(substr($v['pay_orderid'], 0, 8)));  //获取订单日期
                $tablename = $OrderModel->getRealTableName($date);
                
                $order = $OrderModel->table($tablename)->where(['pay_orderid' => $v['pay_orderid']])->find();
    
                if(!$order || empty($order)) {
                    log_place_order($this->code, $v['pay_orderid'], '未查询到该订单--'.$tablename);    //日志
                    $fail++;
                    continue;
                }
                if($order['pay_status']!='0') {
                    log_place_order($this->code, $v['pay_orderid'], '订单状态异常--' . $v['pay_status']);    //日志
                    $fail++;
                    continue;
                }
                if($order['num'] != 0) {
                    log_place_order($this->code, $v['pay_orderid'], '该订单已处理过:'.$order['num']);    //日志
                    $fail++;
                    continue;
                }
                //通道
                $file = APP_PATH .  'Pay/Controller/' . $v['pay_tongdao'] . 'Controller.class.php';
                if( !file_exists($file) ) {
                    echo "[" . date('Y-m-d H:i:s'). "] 通道文件不存在\r\n";
                    log_place_order($this->code, $v['pay_orderid'], '通道文件不存在--' . $v['pay_tongdao']);    //日志
                    $fail++;
                    continue;
                }
            
                //加锁防止重复提交
                $res = $OrderModel->table($tablename)->where(['id' => $v['id']])->save(['num' => 1]);
                if(!$res) {
                    log_place_order($this->code, $v['pay_orderid'], '加锁失败');    //日志
                    $fail++;
                    continue;
                }
                try {
                    
                    $result = R('Pay/' . $v['pay_tongdao'] . '/queryOrder', [$v['pay_orderid']]);
                    if (FALSE === $result) {
                        $res = $OrderModel->table($tablename)->where(['id' => $v['id']])->save(['num' => 0]);
                        log_place_order($this->code, $v['pay_orderid'], "捕获异常：". json_encode($result, JSON_UNESCAPED_UNICODE));    //日志
                        $fail++;
                    }elseif($result ==='ok'){
                        $success++;
                    }
                } catch (\Exception $e) {
                    log_place_order($this->code, $v['pay_orderid'], "捕获异常：". $e->getMessage());    //日志
                    $res = $OrderModel->table($tablename)->where(['id' => $v['id']])->save(['num' => 0]);
                }
            }
            log_place_order($this->code, date('Y-m-d H:i:s')," 成功：".$success."，失败：".$fail);    //日志
            echo "成功提交：".$success."，失败：".$fail ."\r\n";
        }else{
            log_place_order($this->code, 'sql', $OrderModel->getLastSql());    //日志
            
        }
        exit;
    }
}