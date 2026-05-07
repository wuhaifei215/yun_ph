<?php

namespace Cli\Controller;

use \think\Controller;
use Think\Log;

/**
 * @author mapeijian
 * @date   2018-06-06
 */
class QueryDfOrderController extends Controller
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
        $WttklistModel = D('Wttklist');
        $map['status'] = '1';
        $map['df_id'] = 39;
        $map['auto_query_num'] = ['lt',2];
        $map['sqdatetime'] = ['between',[date('Y-m-d H:i:s',(time() - 3600 * 12)), date('Y-m-d H:i:s',(time()-60))]];
        $lists = $WttklistModel->getOrderByDateRange('*',$map, '0,100', 'id asc, auto_query_num asc');

        Log::record("本次计划任务查询\n".count($lists).'个订单', Log::INFO);
        echo "本次计划任务查询".count($lists)."个订单\r\n";
        $success = $fail = 0;
        foreach($lists as $k => $v){
            $date = date('Ymd', strtotime(substr($v['orderid'], 1, 8)));  //获取订单日期
            $talbe = $WttklistModel->getRealTableName($date);
            $order = $WttklistModel->table($talbe)->where(['id'=>$v['id']])->find();
            
            if($order['status']!='1') {
                log_place_order($this->code, $v['pay_orderid'], '订单状态异常--' . $order['status']);    //日志
                $fail++;
                continue;
            }
            if($order['auto_query_num'] > 1){
                log_place_order($this->code, $v['orderid'], '该订单已处理过:'.$order['auto_query_num']);    //日志
                $fail++;
                continue;
            }
            
                
            $file = APP_PATH . 'Payment/Controller/' . $v['code'] . 'Controller.class.php';
            if( file_exists($file) ) {
                $pfa_list = M('PayForAnother')->where(['id'=>$v['df_id']])->find();
                if(empty($pfa_list)) {
                    continue;
                }
                $result = R('Payment/'.$v['code'].'/PaymentQuery', [$v, $pfa_list]);
                if(FALSE === $result) {
                    
                } else {
                    if(is_array($result)){
                        $success++;
                        $data = [
                            'memo'      => $result['msg'],
                            'df_id'     => $pfa_list['id'],
                            'code'      => $pfa_list['code'],
                            'df_name'   => $pfa_list['title'],
                        ];
                        $this->changeStatus($v['id'], $result['status'], $data, $talbe);
                    }
                }
                
                $WttklistModel->table($talbe)->where(['id'=>$v['id']])->setInc('auto_query_num');
            } else {
            }
        }
        Log::record("[" . date('Y-m-d H:i:s'). "] 成功查询：".$success."个订单\n", Log::INFO);
        echo "成功查询：".$success."个订单\r\n";
        exit;
    }
    
    public function changeStatus($id, $status = 1, $return,$table='Wttklist'){
        $redis = redis_connect();
        // if($redis->get('changestatus' . $status . $id)){
        //     return;
        // }
        // $redis->set('changestatus' . $status . $id,'1',120);
        
        $where = ['id'=>$id, 'status'=>['in', '0,1']];
	    //处理成功返回的数据
        $Wttklist = D('Wttklist');
        $withdraw = $Wttklist->table($table)->where($where)->find();
        if(!$withdraw || empty($withdraw)){
            return;
        }
        $memo = $withdraw['memo'];
        $data = array();
		switch($status){
			case 1:
				//提交代付成功
			   $data['status'] = 1;
			   $data['memo']  = '申请成功！ - '. $return['memo']. date('Y-m-d H:i:s');
			   break;
			case 2:
				 //支付成功
			   $data['status'] = 2;
			   $data['cldatetime'] = date('Y-m-d H:i:s', time());
			   $data['memo']  = '代付成功！';
			   break;
			case 3:
                    // log_place_order( 'DFadd_error', $withdraw['orderid'],  json_encode($withdraw, JSON_UNESCAPED_UNICODE));    //日志
			     try {
			        $contentstr = '失败';
                    M()->startTrans();
    				 //各种失败未返回 并退回金额
                    $Member     = M('Member');
                    $memberInfo = $Member->where(['id' => $withdraw['userid']])->lock(true)->find();
                    if(getPaytypeCurrency($withdraw['paytype']) ==='PHP'){        //菲律宾余额
                        $res1 = $Member->where(['id' => $withdraw['userid']])->save(['balance_php' => array('exp', "balance_php+{$withdraw['tkmoney']}")]);
                        $ymoney = $memberInfo['balance_php'];
                    }
                    if(getPaytypeCurrency($withdraw['paytype']) ==='INR'){        //菲律宾余额
                        $res1 = $Member->where(['id' => $withdraw['userid']])->save(['balance_inr' => array('exp', "balance_inr+{$withdraw['tkmoney']}")]);
                        $ymoney = $memberInfo['balance_inr'];
                    }
                    //2,记录流水订单号
                    $arrayField = array(
                        "userid"     => $withdraw['userid'],
                        "ymoney"     => $ymoney,
                        "money"      => $withdraw['tkmoney'],
                        "gmoney"     => $ymoney + $withdraw['tkmoney'],
                        "datetime"   => date("Y-m-d H:i:s"),
                        "tongdao"    => 0,
                        "transid"    => $withdraw['orderid'],
                        "orderid"    => $withdraw['out_trade_no'],
                        "paytype"    => $withdraw['paytype'],
                        "lx"         => 18,
                        'contentstr' => $contentstr.': '.$withdraw['orderid'],
                    );
                    $Moneychange = D("Moneychange");
                    $tablename = $Moneychange -> getRealTableName($arrayField['datetime']);
                    $res2 = $Moneychange->table($tablename)->add($arrayField);
                    // log_place_order( 'DFadd_error', $withdraw['orderid'],   $Moneychange->table($tablename)->getLastSql());    //日志
                    $sxf_re = true;
                    //代付驳回退回手续费
                    if ($withdraw['df_charge_type'] && $withdraw['sxfmoney']>0) {
                        if(getPaytypeCurrency($withdraw['paytype']) ==='PHP'){        //菲律宾余额
                            $res3 = $Member->where(['id' => $withdraw['userid']])->save(['balance_php' => array('exp', "balance_php+{$withdraw['sxfmoney']}")]);
                        }
                        if(getPaytypeCurrency($withdraw['paytype']) ==='INR'){        //菲律宾余额
                            $res3 = $Member->where(['id' => $withdraw['userid']])->save(['balance_inr' => array('exp', "balance_inr+{$withdraw['sxfmoney']}")]);
                        }
                        if (!$res3) {
                            $sxf_re = false;
                        }
                        $chargeField = array(
                            "userid"     => $withdraw['userid'],
                            "ymoney"     => $ymoney + $withdraw['tkmoney'],
                            "money"      => $withdraw['sxfmoney'],
                            "gmoney"     => $ymoney + $withdraw['tkmoney'] + $withdraw['sxfmoney'],
                            "datetime"   => date("Y-m-d H:i:s"),
                            "tongdao"    => 0,
                            "transid"    => $withdraw['orderid'],
                            "orderid"    => $withdraw['out_trade_no'],
                            "paytype"    => $withdraw['paytype'],
                            "lx"         => 19,
                            'contentstr' => $contentstr.' 结算退回手续费',
                        );
                        $res4 = $Moneychange->table($tablename)->add($chargeField);
                        // $res = M('Moneychange')->add($chargeField);
                        if (!$res4) {
                            $sxf_re = false;
                        }
                    }
    				$message = isset($return['memo'])?$return['memo']:'代付失败！';
    				
    			    $data['status'] = 4;
    			    $data['cldatetime'] = date('Y-m-d H:i:s', time());
    			    $data['memo']  = $message;
    			 //   log_place_order( 'DFadd_error', $withdraw['orderid'], '$res1:' . $res1);    //日志
    			 //   log_place_order( 'DFadd_error', $withdraw['orderid'], '$res2:' . $res2);    //日志
    			 //   log_place_order( 'DFadd_error', $withdraw['orderid'], '$sxf_re:' . $sxf_re);    //日志
    			    
                    if($res1 && $res2 && $sxf_re === true){
                    // log_place_order( 'DFadd_error', $withdraw['orderid'],   11111);    //日志
            		    M()->commit();
            		}else{
                        log_place_order( 'DFadd_error', $withdraw['orderid'],   '数据回滚了');    //日志
            		    M()->rollback();
            		}
			    } catch (\Exception $e) {
                    log_place_order( 'DFadd_error', $withdraw['orderid'] . '$e',  $e);    //日志
                }
			    break;
			default:
				 //订单状态不改变
				 $sta = $Wttklist->table($table)->where(['id' => $id])->getField('status');
				 $data['status'] = $sta;
				 $data['memo']  = '状态不改变！ - '. $return['memo']. date('Y-m-d H:i:s');
				 break;
		}
        $ad = $Wttklist->table($table)->where($where)->save($data);
        if($status == 2 || $status == 3){
            $withdraw['memo'] = $data['memo'];
            $withdraw['status'] = $data['status'];
            $redis->set($withdraw['orderid'],json_encode($withdraw),3600 * 2);
            // $redis->rPush('notifyList_DF', $withdraw['orderid']);
            Automatic_Notify($withdraw['orderid']);
        }
        return;
	}
}