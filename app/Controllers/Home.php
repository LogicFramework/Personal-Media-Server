<?php

declare(strict_types=1);

namespace App\Controllers;

class Home extends BaseController
{
    public function index(): string
    {
        return view('home', ['title' => lang('App.home.title'), 'nav' => 'home']);
    }

    public function movies(): string
    {
        return $this->section('movies', 'movie');
    }

    public function shows(): string
    {
        return $this->section('shows', 'tv');
    }

    public function search(): string
    {
        return $this->section('search', 'search');
    }

    public function myList(): string
    {
        return $this->section('mylist', 'bookmark');
    }

    private function section(string $nav, string $symbol): string
    {
        $heading = lang('App.nav.' . $nav);

        return view('section', ['title' => $heading, 'heading' => $heading, 'nav' => $nav, 'symbol' => $symbol]);
    }
}
