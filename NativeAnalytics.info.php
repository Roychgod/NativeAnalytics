<?php namespace ProcessWire;

$info = array(
    'title' => 'NativeAnalytics',
    'summary' => 'Native first-party analytics dashboard for ProcessWire with traffic, acquisition channels, funnels, compare, exports, event tracking and goals.',
    'version' => 1052,
    'author' => 'Pyxios - Roych (www.pyxios.com)',
    'href' => 'https://processwire.com/talk/topic/31808-native-analytics-%E2%80%94-a-native-analytics-module-for-processwire/',
    'repo' => 'https://github.com/Roychgod/NativeAnalytics',
    'icon' => 'line-chart',
    'autoload' => true,
    'singular' => true,
    // LazyCron (core) is needed too; install() installs it automatically.
    'requires' => array('ProcessWire>=3.0.173', 'PHP>=7.4'),
);
