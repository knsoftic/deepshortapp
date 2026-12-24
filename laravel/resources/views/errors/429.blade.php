@extends('errors.layout')

@section('title', 'Too many requests')
@section('code', '429')
@section('message', 'Too many requests')
@section('hint', 'Slow down a little and try again in a minute.')
