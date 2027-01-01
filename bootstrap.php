<?php

use App\Services\Hook;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Route;

return function (Dispatcher $events) {
    Hook::addRoute(function () {
        Route::middleware('web')->group(function () {
            // 独立的模型库（不放在皮肤库分类里）
            Route::get('models', 'NjitYsm\Controllers\YsmController@index');
            // 常规浏览器式检索：联想词与无刷新局部结果（须在 models/{model} 之前注册）
            Route::get('models/suggest', 'NjitYsm\Controllers\YsmController@suggest');
            Route::get('models/results', 'NjitYsm\Controllers\YsmController@results');
            Route::get('models/{model}', 'NjitYsm\Controllers\YsmController@show')
                ->where('model', '[A-Za-z0-9_-]+');
            // 旧地址兼容重定向
            Route::get('skinlib/models', function () {
                return redirect('/models');
            });
            Route::get('skinlib/models/{model}', function ($model) {
                return redirect('/models/' . $model);
            })->where('model', '[A-Za-z0-9_-]+');

            // 登录用户：上传/管理自己的模型、我的衣柜中的 YSM 模型与目标服务器选择
            Route::middleware('auth')->group(function () {
                Route::get('user/ysm', 'NjitYsm\Controllers\YsmController@uploadPage');
                Route::post('user/ysm/upload', 'NjitYsm\Controllers\YsmController@upload');
                Route::post('user/ysm/{model}/delete', 'NjitYsm\Controllers\YsmController@delete')
                    ->where('model', '[A-Za-z0-9_-]+');
                Route::get('user/closet/ysm-data', 'NjitYsm\Controllers\YsmController@closetData');
                Route::post('ysm/selection', 'NjitYsm\Controllers\YsmController@selection');
                // 参照皮肤流程：模型库先「加入我的衣柜」，衣柜中才可选用；支持移出衣柜（同时取消使用授权）
                Route::post('ysm/closet/{model}', 'NjitYsm\Controllers\YsmController@closetAdd')
                    ->where('model', '[A-Za-z0-9_-]+');
                Route::post('ysm/closet/{model}/remove', 'NjitYsm\Controllers\YsmController@closetRemove')
                    ->where('model', '[A-Za-z0-9_-]+');
            });
        });
    });

    // 侧边栏「浏览」增加独立模型库入口
    Hook::addMenuItem('explore', 2, [
        'title' => '模型库',
        'link' => 'models',
        'icon' => 'fa-cube',
    ]);

    // 我的衣柜页面注入 YSM 模型与目标服务器选择
    Hook::addScriptFileToPage(
        plugin('njit-ysm')->assets('closet-ysm.js'),
        ['user/closet']
    );

    // 上传页注入批量上传脚本
    Hook::addScriptFileToPage(
        plugin('njit-ysm')->assets('batch-upload.js'),
        ['user/ysm']
    );
};
