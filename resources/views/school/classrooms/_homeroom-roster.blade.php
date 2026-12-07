<section id="homeroom-roster" class="homeroom-roster" aria-labelledby="homeroom-roster-title">
    <div class="homeroom-roster-heading">
        <h3 id="homeroom-roster-title"><i class="bi bi-people" aria-hidden="true"></i>{{ __(':session student roster', ['session' => __($rosterSession)]) }}</h3>
        <span class="homeroom-count"><i class="bi bi-people-fill" aria-hidden="true"></i>{{ trans_choice(':count student|:count students', $students->count()) }}</span>
    </div>
    @if($students->isEmpty())
        <p class="p-3 mb-0">{{ __('No active students are enrolled in this session.') }}</p>
    @else
        <div class="table-responsive">
            <table class="homeroom-table">
                <thead><tr><th scope="col">#</th><th scope="col">{{ __('Name') }}</th><th scope="col">{{ __('Gender') }}</th><th scope="col">{{ __('Profile ID') }}</th><th scope="col"><span class="visually-hidden">{{ __('Actions') }}</span></th></tr></thead>
                <tbody>
                    @foreach($students as $student)
                        @php($canViewProfile = $viewableProfiles->has($student->id))
                        <tr>
                            <td>{{ $loop->iteration }}</td>
                            <th scope="row">
                                <div class="homeroom-student">
                                    @include('school.partials.avatar', [
                                        'person' => $student,
                                        'photoUrl' => $canViewProfile ? $student->profile_photo_url : \App\Support\DefaultAvatar::url('student', $student->gender),
                                        'size' => 36,
                                    ])
                                    @if($canViewProfile)
                                        <a href="{{ route('students.show', $student) }}">{{ $student->name }}</a>
                                    @else
                                        <span>{{ $student->name }}</span>
                                    @endif
                                </div>
                            </th>
                            <td>
                                <span class="homeroom-gender" data-gender="{{ $student->gender }}">
                                    @if(in_array($student->gender, ['male', 'female'], true))
                                        <i class="bi bi-gender-{{ $student->gender }}" aria-hidden="true"></i>
                                    @endif
                                    {{ $student->gender ? __(ucfirst($student->gender)) : __('Not provided') }}
                                </span>
                            </td>
                            <td>{{ $student->student_number }}</td>
                            <td>
                                @if($canViewProfile)
                                    <a class="homeroom-profile-action" href="{{ route('students.show', $student) }}" aria-label="{{ __('View profile for :name', ['name' => $student->name]) }}"><i class="bi bi-three-dots" aria-hidden="true"></i></a>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>
